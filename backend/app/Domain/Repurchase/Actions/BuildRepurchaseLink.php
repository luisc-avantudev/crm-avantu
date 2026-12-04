<?php

namespace App\Domain\Repurchase\Actions;

use App\Domain\Accounts\Models\Product;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Repurchase\Models\RepurchaseLink;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Builds the store cart link of a repurchase: the habitual product (or the
 * substitute a reminder offers) or the last basket, each with the quantity
 * the customer usually buys. The customer gets a short tracked link
 * (/r/{tenant}/{token}) that redirects to the cart. With the stock check on,
 * a basket product that ran out is swapped for its substitute, or left out.
 */
final class BuildRepurchaseLink
{
    public function __construct(private readonly TenantContext $context, private readonly ConnectorManager $connectors, private readonly StockGate $stock) {}

    /** The link for a message, created once per message and mode. Empty when the store cart is not configured. */
    public function forMessage(CommunicationMessage $message, string $mode): string
    {
        if (RepurchaseSettings::of($this->context->getOrFail())->cartUrl === null) {
            return '';
        }
        $existing = RepurchaseLink::query()->where('message_id', $message->id)->where('mode', $mode)->first();
        $productId = (int) ($message->metadata['substitute_product_id'] ?? $message->product_id);
        $link = $existing ?? $this->create($message->account_id, $mode, $message->product_id === null ? null : $productId, $message->contact_id, $message->id, $message->product_id);

        return $link === null ? '' : self::publicUrl($link);
    }

    /**
     * @param  int|null  $boughtProductId  the product whose usual quantity is used (the original one when a substitute is offered)
     */
    public function create(int $accountId, string $mode, ?int $productId, ?int $contactId = null, ?int $messageId = null, ?int $boughtProductId = null): ?RepurchaseLink
    {
        if (! in_array($mode, RepurchaseLink::MODES, true)) {
            throw new InvalidArgumentException("Unknown repurchase link mode [{$mode}].");
        }
        $settings = RepurchaseSettings::of($this->context->getOrFail());
        if ($settings->cartUrl === null) {
            return null;
        }
        $items = $mode === 'basket' ? $this->lastBasket($accountId) : $this->habitual($accountId, $productId, $boughtProductId ?? $productId);
        if ($items === []) {
            return null;
        }

        return RepurchaseLink::query()->create([
            'token' => Str::random(24),
            'account_id' => $accountId,
            'contact_id' => $contactId,
            'message_id' => $messageId,
            'mode' => $mode,
            'items' => $items,
            'target_url' => self::cartUrl($settings, $items),
            'expires_at' => now()->addDays($settings->linkDays),
        ]);
    }

    public static function publicUrl(RepurchaseLink $link): string
    {
        $slug = app(TenantContext::class)->getOrFail()->slug;

        return rtrim((string) config('app.url'), '/').'/r/'.$slug.'/'.$link->token;
    }

    /** @param list<array{key: string, quantity: float}> $items */
    public static function cartUrl(RepurchaseSettings $settings, array $items): string
    {
        $parts = array_map(fn (array $item) => strtr($settings->itemFormat, [
            '{key}' => rawurlencode($item['key']),
            '{quantity}' => self::quantity($item['quantity']),
        ]), $items);

        return str_replace('{items}', implode($settings->itemSeparator, $parts), (string) $settings->cartUrl);
    }

    /** @return list<array{product_id: int, name: string, key: string, quantity: float}> */
    private function habitual(int $accountId, ?int $productId, ?int $boughtProductId): array
    {
        $product = $productId === null ? null : Product::query()->find($productId);
        $key = $product?->getAttribute($this->connectors->productKey());
        if ($product === null || ! is_string($key) || $key === '') {
            return [];
        }
        $quantity = DB::table('order_items')
            ->join('orders', fn ($join) => $join->on('orders.tenant_id', '=', 'order_items.tenant_id')->on('orders.id', '=', 'order_items.order_id'))
            ->where('orders.tenant_id', $this->context->id())
            ->where('orders.account_id', $accountId)->where('orders.status', 'completed')
            ->where('order_items.product_id', $boughtProductId)
            ->orderByDesc('orders.occurred_at')->value('order_items.quantity');

        return [['product_id' => $product->id, 'name' => $product->name, 'key' => $key, 'quantity' => max(1.0, (float) ($quantity ?? 1))]];
    }

    /** @return list<array{product_id: int, name: string, key: string, quantity: float}> */
    private function lastBasket(int $accountId): array
    {
        $field = $this->connectors->productKey();
        $orderId = DB::table('orders')->where('tenant_id', $this->context->id())->where('account_id', $accountId)->where('status', 'completed')
            ->orderByDesc('occurred_at')->value('id');
        if ($orderId === null) {
            return [];
        }
        $rows = DB::table('order_items')
            ->join('products', fn ($join) => $join->on('products.tenant_id', '=', 'order_items.tenant_id')->on('products.id', '=', 'order_items.product_id'))
            ->where('order_items.tenant_id', $this->context->id())->where('order_items.order_id', $orderId)
            ->where('products.is_active', true)->whereNotNull("products.{$field}")
            ->orderBy('order_items.id')
            ->get(['products.id', 'products.name', "products.{$field} as product_key", 'order_items.quantity']);

        $items = [];
        foreach ($rows as $row) {
            $item = ['product_id' => (int) $row->id, 'name' => (string) $row->name, 'key' => (string) $row->product_key];
            if ($this->stock->enabled()) {
                $decision = $this->stock->decide($accountId, (int) $row->id);
                if ($decision->action === 'postpone') {
                    continue;
                }
                $substitute = $decision->action === 'substitute' ? Product::query()->find($decision->productId) : null;
                if ($substitute !== null) {
                    $item = ['product_id' => $substitute->id, 'name' => $substitute->name, 'key' => (string) $substitute->getAttribute($field)];
                }
            }
            $items[$item['product_id']] ??= [...$item, 'quantity' => 0.0];
            $items[$item['product_id']]['quantity'] += (float) $row->quantity;
        }

        return array_values($items);
    }

    private static function quantity(float $quantity): string
    {
        return floor($quantity) === $quantity ? (string) (int) $quantity : rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }
}
