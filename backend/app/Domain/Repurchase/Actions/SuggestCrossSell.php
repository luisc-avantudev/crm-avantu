<?php

namespace App\Domain\Repurchase\Actions;

use App\Domain\Accounts\Models\Product;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Repurchase\Models\CrossSellRule;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cross-sell suggestions for one account from the tenant's cross_sell_rules:
 * a rule fires when the account bought its product or category inside the
 * rule's window (and belongs to its segment, if it has one). It suggests a
 * product, or the best-selling active products of a category, that the
 * account has not bought in that window. With the stock check on, only
 * products in stock are suggested.
 */
final class SuggestCrossSell
{
    private const DEFAULT_WINDOW_DAYS = 180;

    public function __construct(private readonly TenantContext $context, private readonly ConnectorManager $connectors) {}

    /** @return list<array{product_id: int, name: string, brand: string|null, category: string|null, rule_id: int, rule: string, because: string}> */
    public function forAccount(int $accountId, int $limit = 3): array
    {
        $rules = CrossSellRule::query()->with(['ifProduct:id,name', 'suggestProduct'])->where('is_active', true)->orderByDesc('priority')->orderBy('id')->get();
        if ($rules->isEmpty()) {
            return [];
        }
        $purchases = $this->purchases($accountId);
        if ($purchases->isEmpty()) {
            return [];
        }

        $suggestions = [];
        foreach ($rules as $rule) {
            $window = (int) ($rule->conditions['within_days'] ?? self::DEFAULT_WINDOW_DAYS);
            $minDays = (int) ($rule->conditions['min_days_since'] ?? 0);
            $trigger = $purchases->first(fn (object $row) => ($rule->if_product_id !== null ? (int) $row->product_id === $rule->if_product_id : mb_strtolower((string) $row->category) === mb_strtolower((string) $rule->if_category))
                && now()->parse($row->last_at)->between(now()->subDays($window), now()->subDays($minDays)));
            if ($trigger === null || ! $this->inSegment($accountId, $rule->conditions['segment_id'] ?? null)) {
                continue;
            }
            $owned = $purchases->filter(fn (object $row) => now()->parse($row->last_at)->gte(now()->subDays($window)))->pluck('product_id')->map(fn ($id) => (int) $id)->all();
            foreach ($this->candidates($rule) as $product) {
                if (in_array($product->id, $owned, true) || isset($suggestions[$product->id])) {
                    continue;
                }
                $suggestions[$product->id] = [
                    'product_id' => $product->id, 'name' => $product->name, 'brand' => $product->brand, 'category' => $product->category,
                    'rule_id' => $rule->id, 'rule' => $rule->name,
                    'because' => 'Compró '.($rule->ifProduct->name ?? $rule->if_category ?? 'un producto relacionado'),
                ];
            }
        }

        return array_slice($this->inStock(array_values($suggestions)), 0, $limit);
    }

    /** @return Collection<int, object{product_id: int, category: string|null, last_at: string}> */
    private function purchases(int $accountId): Collection
    {
        /** @var Collection<int, object{product_id: int, category: string|null, last_at: string}> */
        return DB::table('order_items')
            ->join('orders', fn ($join) => $join->on('orders.tenant_id', '=', 'order_items.tenant_id')->on('orders.id', '=', 'order_items.order_id'))
            ->join('products', fn ($join) => $join->on('products.tenant_id', '=', 'order_items.tenant_id')->on('products.id', '=', 'order_items.product_id'))
            ->where('orders.tenant_id', $this->context->id())->where('orders.account_id', $accountId)->where('orders.status', 'completed')
            ->groupBy('order_items.product_id', 'products.category')
            ->get(['order_items.product_id', 'products.category', DB::raw('MAX(orders.occurred_at) AS last_at')]);
    }

    /** @return iterable<Product> */
    private function candidates(CrossSellRule $rule): iterable
    {
        if ($rule->suggest_product_id !== null) {
            return $rule->suggestProduct !== null && $rule->suggestProduct->is_active ? [$rule->suggestProduct] : [];
        }

        return Product::query()->where('is_active', true)->whereRaw('LOWER(category) = ?', [mb_strtolower((string) $rule->suggest_category)])
            ->withCount(['orderItems as recent_sales' => fn ($query) => $query->whereHas('order', fn ($order) => $order->where('occurred_at', '>=', now()->subDays(90)))])
            ->orderByDesc('recent_sales')->orderBy('name')->limit(5)->get();
    }

    private function inSegment(int $accountId, mixed $segmentId): bool
    {
        return ! is_numeric($segmentId) || DB::table('segment_memberships')->where('tenant_id', $this->context->id())
            ->where('segment_id', (int) $segmentId)->where('account_id', $accountId)->whereNull('exited_at')->exists();
    }

    /**
     * @param  list<array{product_id: int, name: string, brand: string|null, category: string|null, rule_id: int, rule: string, because: string}>  $suggestions
     * @return list<array{product_id: int, name: string, brand: string|null, category: string|null, rule_id: int, rule: string, because: string}>
     */
    private function inStock(array $suggestions): array
    {
        $settings = RepurchaseSettings::of($this->context->getOrFail());
        if (! $settings->stockCheck || $suggestions === []) {
            return $suggestions;
        }
        $field = $this->connectors->productKey();
        $keys = Product::query()->whereIn('id', array_column($suggestions, 'product_id'))->pluck($field, 'id');
        try {
            $stock = $this->connectors->inventory()->availability(array_values(array_filter($keys->all(), 'is_string')));
        } catch (ConnectorUnavailable) {
            return [];
        }

        return array_values(array_filter($suggestions, fn (array $item) => ($stock[$keys[$item['product_id']] ?? ''] ?? null)?->inStock($settings->lowStockThreshold) ?? false));
    }
}
