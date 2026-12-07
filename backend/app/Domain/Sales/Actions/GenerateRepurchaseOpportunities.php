<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Sales\Models\Opportunity;
use App\Domain\Sales\Support\SalesSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Opportunities from overdue repurchases in organization accounts: when the
 * estimated repurchase date of a product passed grace_days ago (but not more
 * than max_days_overdue), the account gets an opportunity in the first stage
 * of the default pipeline, worth its usual quantity at the last price paid.
 *
 * The key repurchase:{account}:{product}:{estimated date} makes it run once
 * per cycle: a new purchase moves the estimated date and starts a new cycle.
 */
final class GenerateRepurchaseOpportunities
{
    public function __construct(private readonly TenantContext $context, private readonly EnsureDefaultPipeline $pipelines) {}

    /** @return int opportunities created */
    public function handle(): int
    {
        $tenant = $this->context->getOrFail();
        $settings = SalesSettings::of($tenant);
        if (! $settings->repurchaseOpportunities) {
            return 0;
        }
        $pipeline = $this->pipelines->handle();
        $stage = $pipeline->firstOpenStage();
        if ($stage === null) {
            return 0;
        }

        $now = now();
        $cycles = AccountProductCycle::query()
            ->whereNotNull('next_estimated_at')
            ->where('next_estimated_at', '<', $now->copy()->subDays($settings->graceDays))
            ->where('next_estimated_at', '>=', $now->copy()->subDays($settings->maxDaysOverdue))
            ->whereHas('account', fn ($query) => $query->where('type', 'organization'))
            ->with(['account:id,name', 'product:id,name'])
            ->get();

        $created = 0;
        foreach ($cycles as $cycle) {
            $key = "repurchase:{$cycle->account_id}:{$cycle->product_id}:".$cycle->next_estimated_at?->format('Y-m-d');
            if (Opportunity::query()->where('source_key', $key)->exists()) {
                continue;
            }
            $amount = $this->usualAmount($tenant->id, $cycle->account_id, $cycle->product_id);
            try {
                DB::transaction(fn () => Opportunity::query()->create([
                    'account_id' => $cycle->account_id,
                    'pipeline_id' => $pipeline->id,
                    'stage_id' => $stage->id,
                    'name' => 'Recompra: '.($cycle->product->name ?? 'producto habitual'),
                    'amount' => $amount,
                    'currency' => $tenant->currency,
                    'expected_close_date' => $now->copy()->addDays($settings->closeInDays)->toDateString(),
                    'status' => 'open',
                    'stage_changed_at' => $now,
                    'source' => 'repurchase',
                    'source_key' => $key,
                    'notes' => 'Creada automáticamente: la fecha estimada de recompra ('.$cycle->next_estimated_at?->setTimezone($tenant->timezone)->format('Y-m-d').') pasó sin una nueva compra.',
                ]));
                $created++;
            } catch (UniqueConstraintViolationException) {
                // Created by a concurrent run.
            }
        }

        return $created;
    }

    /** Average quantity of the last three purchases at the last unit price. */
    private function usualAmount(int $tenantId, int $accountId, int $productId): float
    {
        $rows = DB::select(<<<'SQL'
            SELECT i.quantity, i.unit_price
            FROM order_items i JOIN orders o ON o.tenant_id = i.tenant_id AND o.id = i.order_id
            WHERE i.tenant_id = ? AND o.account_id = ? AND i.product_id = ? AND o.status = 'completed'
            ORDER BY o.occurred_at DESC LIMIT 3
            SQL, [$tenantId, $accountId, $productId]);
        if ($rows === []) {
            return 0;
        }
        $quantity = array_sum(array_map(fn ($row) => (float) $row->quantity, $rows)) / count($rows);

        return round($quantity * (float) $rows[0]->unit_price, 2);
    }
}
