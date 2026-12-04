<?php

namespace App\Domain\Integrations\Connectors;

use App\Domain\Integrations\Contracts\InventoryProvider;
use App\Domain\Integrations\Contracts\PriceProvider;
use App\Domain\Integrations\Contracts\ReservationProvider;
use App\Domain\Integrations\Support\Availability;
use App\Domain\Integrations\Support\ConnectorUnavailable;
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
 */
final class HttpConnector implements InventoryProvider, PriceProvider, ReservationProvider
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $token,
        private readonly bool $reservations = false,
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
