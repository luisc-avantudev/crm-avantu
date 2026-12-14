<?php

namespace App\Domain\Integrations\Actions;

use App\Domain\Accounts\Models\Product;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Integrations\Mail\StockAlertsMail;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\Models\IntegrationRun;
use App\Domain\Integrations\Models\StockAlert;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Integrations\Webhooks\WebhookPublisher;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Out-of-stock alerts with estimated demand: for every product that customers
 * are expected to buy within the horizon (estimated repurchase date between
 * `horizon` days ago and `horizon` days ahead), asks the connector for stock.
 * A product at or below the low-stock threshold opens an alert with the number
 * of customers and the units they usually buy; it is resolved when stock comes
 * back or the demand goes away. Unknown availability opens nothing. The
 * alerts a check opens are emailed to the tenant's alert recipients, once.
 */
final class CheckStockAlerts
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ConnectorManager $connectors,
        private readonly WebhookPublisher $webhooks,
    ) {}

    /** @return array{opened: int, resolved: int, open: int} */
    public function handle(): array
    {
        $tenant = $this->context->getOrFail();
        $settings = RepurchaseSettings::of($tenant);
        $run = IntegrationRun::query()->create(['operation' => 'stock_check', 'started_at' => now()]);
        $demand = $this->demand($tenant->id, $settings->demandHorizonDays);
        $field = $this->connectors->productKey();
        $keys = Product::query()->whereIn('id', array_keys($demand))->whereNotNull($field)->pluck($field, 'id');

        try {
            $stock = $keys->isEmpty() ? [] : $this->connectors->inventory()->availability(array_values($keys->all()));
        } catch (ConnectorUnavailable $error) {
            $run->update(['finished_at' => now(), 'failed' => 1, 'errors' => [['message' => $error->getMessage()]]]);
            Integration::query()->update(['last_error' => mb_substr($error->getMessage(), 0, 2000)]);

            return ['opened' => 0, 'resolved' => 0, 'open' => StockAlert::query()->whereNull('resolved_at')->count()];
        }

        $opened = [];
        $outOfStock = [];
        foreach ($keys as $productId => $key) {
            $availability = $stock[$key] ?? null;
            if ($availability === null || $availability->inStock($settings->lowStockThreshold)) {
                continue;
            }
            $outOfStock[] = $productId;
            $values = [
                'quantity' => $availability->quantity, 'demand_accounts' => $demand[$productId]['accounts'], 'demand_units' => $demand[$productId]['units'],
                'horizon_days' => $settings->demandHorizonDays, 'evaluated_at' => now(),
            ];
            $alert = StockAlert::query()->whereNull('resolved_at')->where('product_id', $productId)->where('store', '')->first();
            if ($alert !== null) {
                $alert->update($values);

                continue;
            }
            $alert = StockAlert::query()->create(['product_id' => $productId, 'store' => '', 'opened_at' => now(), ...$values]);
            $opened[] = $alert;
            $this->webhooks->publish('stock.alert_opened', $this->payload($alert));
        }

        $resolved = 0;
        foreach (StockAlert::query()->whereNull('resolved_at')->whereNotIn('product_id', $outOfStock)->get() as $alert) {
            $alert->update(['resolved_at' => now(), 'evaluated_at' => now()]);
            $resolved++;
            $this->webhooks->publish('stock.alert_resolved', $this->payload($alert));
        }
        $run->update(['finished_at' => now(), 'read' => $keys->count(), 'created' => count($opened), 'updated' => $resolved]);
        $open = StockAlert::query()->whereNull('resolved_at')->count();
        $this->email($opened, $settings, $tenant->name, $open);

        return ['opened' => count($opened), 'resolved' => $resolved, 'open' => $open];
    }

    /**
     * One email with the alerts this check opened. A mail failure is reported
     * but does not undo the check: the alerts stay on screen.
     *
     * @param  list<StockAlert>  $opened
     */
    private function email(array $opened, RepurchaseSettings $settings, string $tenantName, int $open): void
    {
        if ($opened === [] || $settings->alertEmails === []) {
            return;
        }
        $number = fn (float $value) => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
        $alerts = array_map(function (StockAlert $alert) use ($number) {
            $alert->load('product:id,name,sku,substitute_group');

            return [
                'name' => (string) $alert->product?->name, 'sku' => $alert->product?->sku, 'group' => $alert->product?->substitute_group,
                'quantity' => $alert->quantity === null ? '—' : $number((float) $alert->quantity),
                'accounts' => $alert->demand_accounts, 'units' => $number((float) $alert->demand_units),
            ];
        }, $opened);
        usort($alerts, fn (array $a, array $b) => $b['accounts'] <=> $a['accounts']);

        try {
            Mail::to($settings->alertEmails)->send(new StockAlertsMail($tenantName, $alerts, $settings->demandHorizonDays, $open));
        } catch (Throwable $error) {
            report($error);
        }
    }

    /** @return array<int, array{accounts: int, units: float}> by product id */
    private function demand(int $tenantId, int $horizon): array
    {
        // App clock, not the database's, so the window follows Carbon (and frozen test time).
        $now = now()->toIso8601String();
        $rows = DB::select(<<<'SQL'
            WITH due AS (
                SELECT account_id, product_id FROM account_product_cycles
                 WHERE tenant_id = ? AND next_estimated_at BETWEEN ?::timestamptz - make_interval(days => ?) AND ?::timestamptz + make_interval(days => ?)
            ), last_quantity AS (
                SELECT DISTINCT ON (o.account_id, i.product_id) o.account_id, i.product_id, i.quantity
                  FROM orders o JOIN order_items i ON i.tenant_id = o.tenant_id AND i.order_id = o.id
                 WHERE o.tenant_id = ? AND o.status = 'completed' AND i.product_id IS NOT NULL
                 ORDER BY o.account_id, i.product_id, o.occurred_at DESC
            )
            SELECT due.product_id, COUNT(*) AS accounts, SUM(COALESCE(last_quantity.quantity, 1)) AS units
              FROM due LEFT JOIN last_quantity USING (account_id, product_id)
             GROUP BY due.product_id
        SQL, [$tenantId, $now, $horizon, $now, $horizon, $tenantId]);

        $demand = [];
        foreach ($rows as $row) {
            $demand[(int) $row->product_id] = ['accounts' => (int) $row->accounts, 'units' => (float) $row->units];
        }

        return $demand;
    }

    /** @return array<string, mixed> */
    private function payload(StockAlert $alert): array
    {
        $alert->loadMissing('product:id,name,sku,external_id');

        return [
            'alert_id' => $alert->id, 'product' => ['id' => $alert->product_id, 'name' => $alert->product?->name, 'sku' => $alert->product?->sku, 'external_id' => $alert->product?->external_id],
            'quantity' => $alert->quantity === null ? null : (float) $alert->quantity, 'demand_accounts' => $alert->demand_accounts, 'demand_units' => (float) $alert->demand_units,
            'horizon_days' => $alert->horizon_days, 'opened_at' => $alert->opened_at->toIso8601String(), 'resolved_at' => $alert->resolved_at?->toIso8601String(),
        ];
    }
}
