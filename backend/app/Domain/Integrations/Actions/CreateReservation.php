<?php

namespace App\Domain\Integrations\Actions;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Product;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Integrations\Models\StockReservation;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Integrations\Webhooks\WebhookPublisher;
use Illuminate\Validation\ValidationException;

/**
 * Reserves stock for a customer in the source system. Only when the tenant's
 * connector says the source allows it; the CRM never holds stock itself.
 */
final class CreateReservation
{
    public function __construct(private readonly ConnectorManager $connectors, private readonly WebhookPublisher $webhooks) {}

    public function handle(Account $account, Product $product, float $quantity, ?string $store, int $days, ?int $userId): StockReservation
    {
        $provider = $this->connectors->reservations();
        if (! $provider->supportsReservations()) {
            throw ValidationException::withMessages(['product_id' => 'El sistema de origen de este tenant no permite reservas.']);
        }
        $key = $product->getAttribute($this->connectors->productKey());
        if (! is_string($key) || $key === '') {
            throw ValidationException::withMessages(['product_id' => 'El producto no tiene el código con el que lo identifica el sistema de origen.']);
        }
        $until = now()->addDays($days);
        try {
            $reference = $provider->reserve($key, $quantity, $store, $account->document_number ?? (string) $account->id, $until);
        } catch (ConnectorUnavailable $error) {
            throw ValidationException::withMessages(['product_id' => $error->getMessage()]);
        }

        $reservation = StockReservation::query()->create([
            'account_id' => $account->id, 'product_id' => $product->id, 'quantity' => $quantity, 'store' => $store,
            'external_reference' => $reference, 'status' => 'reserved', 'expires_at' => $until, 'created_by' => $userId,
        ]);
        $this->webhooks->publish('reservation.created', [
            'reservation_id' => $reservation->id, 'external_reference' => $reference, 'account_id' => $account->id,
            'product' => ['id' => $product->id, 'name' => $product->name, 'sku' => $product->sku], 'quantity' => $quantity, 'store' => $store,
            'expires_at' => $until->toIso8601String(),
        ]);

        return $reservation;
    }
}
