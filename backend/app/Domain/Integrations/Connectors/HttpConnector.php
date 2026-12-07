<?php

namespace App\Domain\Integrations\Connectors;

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
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * A live connector: a relay in front of the source system (for example the
 * eSuite adapter) that answers three calls, authenticated with a bearer token.
 * The contract is in docs/integrations/inventory-and-repurchase.md.
 *
 *   POST {endpoint}/availability  {keys, store}            → {data: [{key, quantity, available?}]}
 *   POST {endpoint}/prices        {keys, account_ref}      → {data: [{key, price, list_price?, promotion?, currency?}]}
 *   POST {endpoint}/reservations  {key, quantity, store, account_ref, expires_at} → {reservation_id}
 *   POST {endpoint}/orders        {number, account_ref, currency, items, totals} → {order_id}        (B2B, optional)
 *   POST {endpoint}/credit        {account_ref} → {data: {limit, available, overdue, term_days, blocked}} (B2B, optional)
 */
final class HttpConnector implements CreditProvider, InventoryProvider, OrderSink, PriceProvider, ReservationProvider
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $token,
        private readonly bool $reservations = false,
        private readonly bool $orders = false,
        private readonly bool $creditTerms = false,
    ) {}

    public function availability(array $keys, ?string $store = null): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($keys)), 200) as $chunk) {
            foreach ($this->call('availability', ['keys' => $chunk, 'store' => $store]) as $row) {
                if (is_array($row) && isset($row['key']) && is_numeric($row['quantity'] ?? null)) {
                    $key = (string) $row['key'];
                    $result[$key] = new Availability($key, (float) $row['quantity'], isset($row['available']) ? (bool) $row['available'] : null);
                }
            }
        }

        return $result;
    }

    public function prices(array $keys, ?string $accountRef = null): array
    {
        $result = [];
        foreach (array_chunk(array_values(array_unique($keys)), 200) as $chunk) {
            foreach ($this->call('prices', ['keys' => $chunk, 'account_ref' => $accountRef]) as $row) {
                if (is_array($row) && isset($row['key']) && is_numeric($row['price'] ?? null)) {
                    $key = (string) $row['key'];
                    $result[$key] = new ProductPrice(
                        $key,
                        (float) $row['price'],
                        is_numeric($row['list_price'] ?? null) ? (float) $row['list_price'] : null,
                        isset($row['promotion']) && is_string($row['promotion']) ? $row['promotion'] : null,
                        isset($row['currency']) && is_string($row['currency']) ? strtoupper($row['currency']) : null,
                    );
                }
            }
        }

        return $result;
    }

    public function supportsReservations(): bool
    {
        return $this->reservations;
    }

    public function reserve(string $key, float $quantity, ?string $store, ?string $accountRef, ?CarbonInterface $until): string
    {
        if (! $this->reservations) {
            throw new ConnectorUnavailable('El sistema de origen no permite reservas.');
        }
        try {
            $response = $this->client()->post($this->url('reservations'), [
                'key' => $key, 'quantity' => $quantity, 'store' => $store, 'account_ref' => $accountRef, 'expires_at' => $until?->toIso8601String(),
            ])->throw();
        } catch (Throwable $error) {
            throw new ConnectorUnavailable('El sistema de origen no confirmó la reserva: '.$error->getMessage(), 0, $error);
        }
        $id = $response->json('reservation_id');
        if (! is_scalar($id) || (string) $id === '') {
            throw new ConnectorUnavailable('El sistema de origen no devolvió el número de la reserva.');
        }

        return (string) $id;
    }

    public function supportsOrders(): bool
    {
        return $this->orders;
    }

    public function submitOrder(array $order): string
    {
        if (! $this->orders) {
            throw new ConnectorUnavailable('El sistema de origen no recibe pedidos.');
        }
        try {
            $response = $this->client()->post($this->url('orders'), $order)->throw();
        } catch (Throwable $error) {
            throw new ConnectorUnavailable('El sistema de origen no recibió el pedido: '.$error->getMessage(), 0, $error);
        }
        $id = $response->json('order_id');
        if (! is_scalar($id) || (string) $id === '') {
            throw new ConnectorUnavailable('El sistema de origen no devolvió el número del pedido.');
        }

        return (string) $id;
    }

    public function supportsCredit(): bool
    {
        return $this->creditTerms;
    }

    public function credit(string $accountRef): ?CreditTerms
    {
        if (! $this->creditTerms) {
            return null;
        }
        try {
            $data = $this->client()->post($this->url('credit'), ['account_ref' => $accountRef])->throw()->json('data');
        } catch (Throwable $error) {
            throw new ConnectorUnavailable('El conector no respondió (credit): '.$error->getMessage(), 0, $error);
        }
        if (! is_array($data)) {
            return null;
        }
        $number = fn (string $key): ?float => is_numeric($data[$key] ?? null) ? (float) $data[$key] : null;

        return new CreditTerms(
            limit: $number('limit'),
            available: $number('available'),
            overdue: $number('overdue'),
            termDays: is_numeric($data['term_days'] ?? null) ? (int) $data['term_days'] : null,
            blocked: (bool) ($data['blocked'] ?? false),
            currency: isset($data['currency']) && is_string($data['currency']) ? strtoupper($data['currency']) : null,
            note: isset($data['note']) && is_string($data['note']) ? mb_substr($data['note'], 0, 255) : null,
        );
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<mixed>
     */
    private function call(string $operation, array $body): array
    {
        try {
            $data = $this->client()->post($this->url($operation), $body)->throw()->json('data');
        } catch (Throwable $error) {
            throw new ConnectorUnavailable("El conector no respondió ({$operation}): ".$error->getMessage(), 0, $error);
        }
        if (! is_array($data)) {
            throw new ConnectorUnavailable("El conector respondió sin datos ({$operation}).");
        }

        return array_values($data);
    }

    private function client(): PendingRequest
    {
        return Http::withToken($this->token)->acceptJson()->timeout(10)->retry(2, 200, throw: false);
    }

    private function url(string $operation): string
    {
        return rtrim($this->endpoint, '/').'/'.$operation;
    }
}
