<?php

namespace App\Domain\Repurchase\Actions;

use App\Domain\Accounts\Models\Product;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Integrations\Support\Availability;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Repurchase\Support\StockDecision;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Checks availability before a reminder is scheduled and again right before it
 * is sent, so no reminder goes out for a product that is out of stock
 * (phase 6 exit criterion). See RepurchaseSettings for the policy.
 */
final class StockGate
{
    /** @var array<string, StockDecision> */
    private array $decisions = [];

    public function __construct(private readonly TenantContext $context, private readonly ConnectorManager $connectors) {}

    public function enabled(): bool
    {
        return RepurchaseSettings::of($this->context->getOrFail())->stockCheck;
    }

    public function decide(int $accountId, int $productId, ?string $habitualBrand = null): StockDecision
    {
        $settings = RepurchaseSettings::of($this->context->getOrFail());
        if (! $settings->stockCheck) {
            return StockDecision::send($productId);
        }
        $product = Product::query()->find($productId);
        if ($product === null) {
            return StockDecision::send($productId);
        }
        $store = $this->connectors->perStore() ? $this->lastStore($accountId, $productId) : null;

        return $this->decisions[$productId.'|'.$store.'|'.$habitualBrand] ??= $this->evaluate($product, $store, $habitualBrand, $settings);
    }

    /**
     * Applies a decision to a pending message.
     *
     * @return bool true when the message may continue (as is or with a substitute)
     */
    public function apply(CommunicationMessage $message, StockDecision $decision): bool
    {
        $metadata = $message->metadata;
        if ($decision->action !== 'postpone') {
            unset($metadata['postponed_until'], $metadata['stock_reason']);
            if ($decision->action === 'substitute') {
                $metadata['substitute_product_id'] = $decision->productId;
            } else {
                unset($metadata['substitute_product_id']);
            }
            if ($metadata !== $message->metadata) {
                $message->update(['metadata' => $metadata]);
            }

            return true;
        }

        $settings = RepurchaseSettings::of($this->context->getOrFail());
        $first = isset($metadata['first_postponed_at']) ? now()->parse($metadata['first_postponed_at']) : now();
        if ($first->copy()->addDays($settings->maxPostponeDays)->lte(now())) {
            $message->update(['status' => 'suppressed', 'suppression_reason' => 'out_of_stock', 'metadata' => [...$metadata, 'stock_reason' => $decision->reason]]);

            return false;
        }
        $message->update([
            'status' => 'postponed',
            'metadata' => [
                ...$metadata,
                'first_postponed_at' => $first->toIso8601String(),
                'postponed_until' => now()->addDays($settings->postponeDays)->toIso8601String(),
                'stock_reason' => $decision->reason,
            ],
        ]);

        return false;
    }

    /** Whether a postponed message must still wait. */
    public static function waiting(CommunicationMessage $message): bool
    {
        $until = $message->metadata['postponed_until'] ?? null;

        return $message->status === 'postponed' && is_string($until) && now()->parse($until)->isFuture();
    }

    private function evaluate(Product $product, ?string $store, ?string $habitualBrand, RepurchaseSettings $settings): StockDecision
    {
        $field = $this->connectors->productKey();
        $key = $product->getAttribute($field);
        if (! is_string($key) || $key === '') {
            return new StockDecision('postpone', $product->id, 'stock_unknown');
        }
        $substitutes = $settings->outOfStockAction === 'substitute' && $product->substitute_group !== null
            ? Product::query()->where('substitute_group', $product->substitute_group)->whereKeyNot($product->id)->where('is_active', true)->whereNotNull($field)->get()
            : collect();

        try {
            $keys = [$key, ...$substitutes->map(fn (Product $candidate) => (string) $candidate->getAttribute($field))->values()->all()];
            $availability = $this->connectors->inventory()->availability($keys, $store);
        } catch (ConnectorUnavailable) {
            return new StockDecision('postpone', $product->id, 'stock_unknown');
        }

        $own = $availability[$key] ?? null;
        if ($own !== null && $own->inStock($settings->lowStockThreshold)) {
            return StockDecision::send($product->id, $own->quantity);
        }

        // Same brand as the customer usually buys first, then the one with most stock.
        $best = $substitutes
            ->map(fn (Product $candidate) => ['product' => $candidate, 'stock' => $availability[$candidate->getAttribute($field)] ?? null])
            ->filter(fn (array $row) => $row['stock'] instanceof Availability && $row['stock']->inStock($settings->lowStockThreshold))
            ->sortBy([
                fn (array $a, array $b) => (int) ($b['product']->brand === ($habitualBrand ?? $product->brand)) <=> (int) ($a['product']->brand === ($habitualBrand ?? $product->brand)),
                fn (array $a, array $b) => $b['stock']->quantity <=> $a['stock']->quantity,
            ])
            ->first();
        if ($best !== null) {
            return new StockDecision('substitute', $best['product']->id, 'out_of_stock', $best['stock']->quantity);
        }

        return new StockDecision('postpone', $product->id, $own === null ? 'stock_unknown' : 'out_of_stock', $own?->quantity);
    }

    private function lastStore(int $accountId, int $productId): ?string
    {
        $store = DB::table('orders')
            ->join('order_items', fn ($join) => $join->on('order_items.tenant_id', '=', 'orders.tenant_id')->on('order_items.order_id', '=', 'orders.id'))
            ->where('orders.tenant_id', $this->context->id())
            ->where('orders.account_id', $accountId)->where('order_items.product_id', $productId)
            ->orderByDesc('orders.occurred_at')->value('orders.store');

        return is_string($store) && $store !== '' ? $store : null;
    }
}
