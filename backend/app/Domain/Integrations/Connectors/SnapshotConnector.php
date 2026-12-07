<?php

namespace App\Domain\Integrations\Connectors;

use App\Domain\Accounts\Models\PriceList;
use App\Domain\Accounts\Models\PriceListItem;
use App\Domain\Accounts\Models\Product;
use App\Domain\Integrations\Contracts\CreditProvider;
use App\Domain\Integrations\Contracts\InventoryProvider;
use App\Domain\Integrations\Contracts\OrderSink;
use App\Domain\Integrations\Contracts\PriceProvider;
use App\Domain\Integrations\Contracts\ReservationProvider;
use App\Domain\Integrations\Models\InventoryLevel;
use App\Domain\Integrations\Support\Availability;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Integrations\Support\CreditTerms;
use App\Domain\Integrations\Support\ProductPrice;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The fallback connector for tenants without a live one: stock is what the
 * source system last pushed to POST /api/integrations/inventory/sync, prices
 * come from the CRM's price lists. It cannot reserve stock, receive orders
 * or read credit conditions.
 *
 * Prices: the list price is the one in the tenant's base list (repurchase
 * settings, else the oldest active list). If another active list, inside its
 * dates, has a lower price, that is the promotional price and the list's name
 * is the promotion.
 */
final class SnapshotConnector implements CreditProvider, InventoryProvider, OrderSink, PriceProvider, ReservationProvider
{
    public function __construct(private readonly string $productKey = 'sku', private readonly ?string $basePriceList = null) {}

    public function availability(array $keys, ?string $store = null): array
    {
        $products = $this->products($keys);
        $levels = InventoryLevel::query()->whereIn('product_id', $products->keys())->get()->groupBy('product_id');
        $result = [];
        foreach ($products as $productId => $key) {
            $rows = $levels->get($productId);
            if ($rows === null) {
                continue;
            }
            $row = $store !== null ? $rows->firstWhere('store', $store) : $rows->firstWhere('store', '');
            $free = $row !== null
                ? (float) $row->quantity - (float) $row->reserved
                : ($store === null ? $rows->sum(fn (InventoryLevel $level) => (float) $level->quantity - (float) $level->reserved) : null);
            if ($free !== null) {
                $result[$key] = new Availability($key, $free);
            }
        }

        return $result;
    }

    public function prices(array $keys, ?string $accountRef = null): array
    {
        $products = $this->products($keys);
        $lists = PriceList::query()->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->orderBy('id')->get();
        $base = ($this->basePriceList !== null ? $lists->firstWhere('key', $this->basePriceList) : null) ?? $lists->first();
        if ($base === null) {
            return [];
        }
        $items = PriceListItem::query()->whereIn('price_list_id', $lists->pluck('id'))->whereIn('product_id', $products->keys())->get()->groupBy('product_id');

        $result = [];
        foreach ($products as $productId => $key) {
            $rows = $items->get($productId);
            $listItem = $rows?->firstWhere('price_list_id', $base->id);
            if ($listItem === null) {
                continue;
            }
            $listPrice = (float) $listItem->unit_price;
            $promo = $rows->filter(fn (PriceListItem $item) => $item->price_list_id !== $base->id && (float) $item->unit_price < $listPrice)
                ->sortBy(fn (PriceListItem $item) => (float) $item->unit_price)->first();
            $result[$key] = new ProductPrice(
                $key,
                $promo !== null ? (float) $promo->unit_price : $listPrice,
                $listPrice,
                $promo !== null ? $lists->firstWhere('id', $promo->price_list_id)?->name : null,
                $base->currency,
            );
        }

        return $result;
    }

    public function supportsReservations(): bool
    {
        return false;
    }

    public function reserve(string $key, float $quantity, ?string $store, ?string $accountRef, ?CarbonInterface $until): string
    {
        throw new ConnectorUnavailable('El sistema de origen no permite reservas.');
    }

    public function supportsOrders(): bool
    {
        return false;
    }

    public function submitOrder(array $order): string
    {
        throw new ConnectorUnavailable('El sistema de origen no recibe pedidos.');
    }

    public function supportsCredit(): bool
    {
        return false;
    }

    public function credit(string $accountRef): ?CreditTerms
    {
        return null;
    }

    /**
     * @param  list<string>  $keys
     * @return Collection<int, string> key by product id
     */
    private function products(array $keys): Collection
    {
        /** @var Collection<int, string> */
        return Product::query()->whereIn($this->productKey, $keys)->pluck($this->productKey, 'id');
    }
}
