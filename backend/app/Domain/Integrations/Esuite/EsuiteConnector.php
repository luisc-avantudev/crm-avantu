<?php

namespace App\Domain\Integrations\Esuite;

use App\Domain\Integrations\Contracts\CreditProvider;
use App\Domain\Integrations\Contracts\InventoryProvider;
use App\Domain\Integrations\Contracts\OrderSink;
use App\Domain\Integrations\Contracts\PriceProvider;
use App\Domain\Integrations\Contracts\ReservationProvider;
use App\Domain\Integrations\Support\Availability;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Integrations\Support\CreditTerms;
use App\Domain\Integrations\Support\ProductPrice;
use Carbon\CarbonInterface;

/**
 * Live stock and prices straight from eSuite, used before a repurchase
 * message goes out. Products are keyed by eSuite's codigointerno.
 *
 * eSuite is read-only for the CRM: no reservations, orders or credit.
 */
final class EsuiteConnector implements CreditProvider, InventoryProvider, OrderSink, PriceProvider, ReservationProvider
{
    public function __construct(private readonly EsuiteClient $client, private readonly EsuiteConfig $config) {}

    public function availability(array $keys, ?string $store = null): array
    {
        $warehouse = is_numeric($store) ? (int) $store : $this->config->warehouseId;
        $result = [];
        foreach (array_values(array_unique($keys)) as $key) {
            $quantity = $warehouse !== null ? $this->warehouseStock($key, $warehouse) : $this->totalStock($key);
            if ($quantity !== null) {
                $result[$key] = new Availability($key, $quantity);
            }
        }

        return $result;
    }

    public function prices(array $keys, ?string $accountRef = null): array
    {
        $result = [];
        foreach (array_values(array_unique($keys)) as $key) {
            $item = $this->client->get('/items/'.rawurlencode($key), ['listaprecio_id' => $this->config->priceListId]);
            if ($item === null) {
                continue;
            }
            $item = $this->unwrap($item);
            $base = $this->number($item['precio_venta_con_impuestos'] ?? null) ?? $this->number($item['precio_venta'] ?? null);
            $listed = $this->listPrice($item['listas_precio'] ?? null);
            $price = $listed ?? $base;
            if ($price !== null) {
                $result[$key] = new ProductPrice($key, $price, $listed !== null && $base !== null && $base > $listed ? $base : null, null, 'COP');
            }
        }

        return $result;
    }

    public function supportsReservations(): bool
    {
        return false;
    }

    public function reserve(string $key, float $quantity, ?string $store, ?string $accountRef, ?CarbonInterface $until): string
    {
        throw new ConnectorUnavailable('eSuite no permite reservas desde el CRM.');
    }

    public function supportsOrders(): bool
    {
        return false;
    }

    public function submitOrder(array $order): string
    {
        throw new ConnectorUnavailable('El CRM solo lee de eSuite: no envía pedidos.');
    }

    public function supportsCredit(): bool
    {
        return false;
    }

    public function credit(string $accountRef): ?CreditTerms
    {
        return null;
    }

    private function totalStock(string $key): ?float
    {
        $item = $this->client->get('/items/'.rawurlencode($key), ['incluir_stock' => 'true']);

        return $item === null ? null : $this->number($this->unwrap($item)['stock_total'] ?? null);
    }

    /** Sums the rows (one per lot) of the product in that warehouse, like the autopay does. */
    private function warehouseStock(string $key, int $warehouse): ?float
    {
        $json = $this->client->get('/inventory/stock', ['codigointerno' => $key, 'bodega_id' => $warehouse]);
        if ($json === null) {
            return null;
        }
        $rows = array_filter((array) ($json['data'] ?? $json), 'is_array');
        if ($rows === []) {
            return 0.0;
        }

        return (float) array_sum(array_map(
            fn (array $row) => $this->number($row['saldo'] ?? $row['cantidad'] ?? $row['existencia'] ?? null) ?? 0.0,
            $rows,
        ));
    }

    private function listPrice(mixed $lists): ?float
    {
        if (! is_array($lists)) {
            return null;
        }
        foreach ($lists as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $id = $entry['listaprecio_id'] ?? $entry['id'] ?? null;
            if ($this->config->priceListId !== null && is_numeric($id) && (int) $id !== $this->config->priceListId) {
                continue;
            }
            $price = $this->number($entry['precio_con_impuestos'] ?? null) ?? $this->number($entry['precio'] ?? null) ?? $this->number($entry['valor'] ?? null);
            if ($price !== null) {
                return $price;
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $json
     * @return array<mixed>
     */
    private function unwrap(array $json): array
    {
        return isset($json['data']) && is_array($json['data']) && ! array_is_list($json['data']) ? $json['data'] : $json;
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
