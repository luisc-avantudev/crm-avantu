<?php

namespace App\Domain\Repurchase\Actions;

use App\Domain\Accounts\Models\Product;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Insights\Models\AccountScore;
use App\Domain\Repurchase\Support\NextBestActionSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Next Best Action by rules: for one account, every enabled rule whose signal
 * is present (segment + purchase-cycle state + scores + cross-sell) proposes
 * an action. Actions are ordered by the rule's weight plus a tenth of the
 * account's priority score. A replenishment for a product that is out of
 * stock offers the substitute, or drops to half its score if there is none.
 */
final class NextBestActions
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly SuggestCrossSell $crossSell,
        private readonly StockGate $stock,
    ) {}

    /** @return list<array{key: string, label: string, signal: string, channel: string, score: float, reason: string, product_id: int|null, product: string|null, stock: string|null}> */
    public function forAccount(int $accountId, int $limit = 5): array
    {
        $tenant = $this->context->getOrFail();
        $score = AccountScore::query()->where('account_id', $accountId)->first();
        $cycles = AccountProductCycle::query()->with('product:id,name,is_active')->where('account_id', $accountId)->whereNotNull('next_estimated_at')
            ->whereHas('product', fn ($product) => $product->where('is_active', true))->get();
        $segments = DB::table('segment_memberships')->where('tenant_id', $tenant->id)->where('account_id', $accountId)->whereNull('exited_at')->pluck('segment_id')->map(fn ($id) => (int) $id)->all();
        $bonus = $score !== null ? (float) $score->priority / 10 : 0.0;
        $now = now();

        $overdue = $cycles->filter(fn (AccountProductCycle $cycle) => $cycle->next_estimated_at?->lt($now) ?? false)->sortBy('next_estimated_at')->first();
        $upcoming = $cycles->filter(fn (AccountProductCycle $cycle) => $cycle->next_estimated_at?->betweenIncluded($now, $now->copy()->addDays(NextBestActionSettings::UPCOMING_DAYS)) ?? false)->sortBy('next_estimated_at')->first();

        $actions = [];
        foreach (NextBestActionSettings::rules($tenant) as $rule) {
            if (! $rule['enabled'] || ($rule['segment_id'] !== null && ! in_array($rule['segment_id'], $segments, true))) {
                continue;
            }
            $min = $rule['min_score'];
            $action = match ($rule['signal']) {
                'cycle_overdue' => $overdue === null ? null : $this->cycleAction($overdue, 'La recompra estaba prevista para el '.$this->date($overdue->next_estimated_at).'.'),
                'cycle_upcoming' => $upcoming === null ? null : $this->cycleAction($upcoming, 'Su recompra estimada es el '.$this->date($upcoming->next_estimated_at).'.'),
                'churn_risk' => $score !== null && (float) $score->churn_risk >= ($min ?? 70)
                    ? $this->plain('Riesgo de abandono de '.round((float) $score->churn_risk).' sobre 100.') : null,
                'second_purchase' => $score !== null && $score->total_orders === 1 && (float) $score->second_purchase_probability >= ($min ?? 50)
                    ? $this->plain('Una sola compra y probabilidad de segunda compra de '.round((float) $score->second_purchase_probability).' sobre 100.') : null,
                'cross_sell' => $this->crossSellAction($accountId),
                'promo_sensitive' => $score !== null && (float) $score->promo_sensitivity >= ($min ?? 50) && ($upcoming ?? $overdue) !== null
                    ? $this->cycleAction($upcoming ?? $overdue, 'Compra con frecuencia en promoción ('.round((float) $score->promo_sensitivity).' sobre 100).') : null,
                default => null,
            };
            if ($action === null) {
                continue;
            }
            $value = $rule['weight'] + $bonus;
            $actions[] = [
                'key' => $rule['key'], 'label' => $rule['label'], 'signal' => $rule['signal'], 'channel' => $rule['channel'],
                'score' => round($action['stock'] === 'out_of_stock' ? $value / 2 : $value, 2),
                'reason' => $action['reason'], 'product_id' => $action['product_id'], 'product' => $action['product'], 'stock' => $action['stock'],
            ];
        }
        usort($actions, fn (array $a, array $b) => $b['score'] <=> $a['score']);

        return array_slice($actions, 0, $limit);
    }

    /** @return array{reason: string, product_id: int|null, product: string|null, stock: string|null} */
    private function cycleAction(AccountProductCycle $cycle, string $reason): array
    {
        $product = $cycle->product;
        if (! $this->stock->enabled()) {
            return ['reason' => $reason, 'product_id' => $cycle->product_id, 'product' => $product?->name, 'stock' => null];
        }
        $decision = $this->stock->decide($cycle->account_id, $cycle->product_id, $cycle->habitual_brand);

        return match ($decision->action) {
            'substitute' => [
                'reason' => $reason.' '.($product->name ?? 'El producto').' está agotado: ofrecer el sustituto.',
                'product_id' => $decision->productId, 'product' => Product::query()->whereKey($decision->productId)->value('name'), 'stock' => 'substitute',
            ],
            'postpone' => ['reason' => $reason.' El producto está agotado y no hay un sustituto disponible.', 'product_id' => $cycle->product_id, 'product' => $product?->name, 'stock' => 'out_of_stock'],
            default => ['reason' => $reason, 'product_id' => $cycle->product_id, 'product' => $product?->name, 'stock' => 'available'],
        };
    }

    /** @return array{reason: string, product_id: null, product: null, stock: null} */
    private function plain(string $reason): array
    {
        return ['reason' => $reason, 'product_id' => null, 'product' => null, 'stock' => null];
    }

    /** @return array{reason: string, product_id: int, product: string, stock: null}|null */
    private function crossSellAction(int $accountId): ?array
    {
        $suggestion = $this->crossSell->forAccount($accountId, 1)[0] ?? null;

        return $suggestion === null ? null : ['reason' => $suggestion['because'].' (regla «'.$suggestion['rule'].'»).', 'product_id' => $suggestion['product_id'], 'product' => $suggestion['name'], 'stock' => null];
    }

    private function date(?\DateTimeInterface $date): string
    {
        $tenant = $this->context->getOrFail();

        if ($date === null) {
            return '';
        }
        $local = Carbon::instance($date)->setTimezone($tenant->timezone ?? 'UTC');

        return $local->settings(['locale' => str_replace('-', '_', $tenant->locale ?? 'es')])->isoFormat('LL');
    }
}
