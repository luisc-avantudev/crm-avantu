<?php

namespace App\Domain\Integrations\Connectors;

use App\Domain\Integrations\Contracts\CreditProvider;
use App\Domain\Integrations\Contracts\InventoryProvider;
use App\Domain\Integrations\Contracts\OrderSink;
use App\Domain\Integrations\Contracts\PriceProvider;
use App\Domain\Integrations\Contracts\ReservationProvider;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Tenancy\TenantContext;

/**
 * Picks the current tenant's connector (README section 10, Manager pattern):
 * the one in `integrations`, or the snapshot connector when there is none.
 */
final class ConnectorManager
{
    /** @var array<int, CreditProvider&InventoryProvider&OrderSink&PriceProvider&ReservationProvider> */
    private array $resolved = [];

    public function __construct(private readonly TenantContext $context) {}

    public function integration(): ?Integration
    {
        return Integration::query()->first();
    }

    public function inventory(): InventoryProvider
    {
        return $this->connector();
    }

    public function prices(): PriceProvider
    {
        return $this->connector();
    }

    public function reservations(): ReservationProvider
    {
        return $this->connector();
    }

    public function orders(): OrderSink
    {
        return $this->connector();
    }

    public function credit(): CreditProvider
    {
        return $this->connector();
    }

    /** The product field the connector identifies products by. */
    public function productKey(): string
    {
        return $this->integration()?->productKey() ?? 'sku';
    }

    /** Whether availability is asked per store (the store of the customer's last purchase). */
    public function perStore(): bool
    {
        return (bool) ($this->integration()->config['per_store'] ?? false);
    }

    public function forget(): void
    {
        $this->resolved = [];
    }

    private function connector(): CreditProvider&InventoryProvider&OrderSink&PriceProvider&ReservationProvider
    {
        $tenant = $this->context->getOrFail('integration connector');

        return $this->resolved[$tenant->id] ??= $this->make($this->integration(), RepurchaseSettings::of($tenant));
    }

    private function make(?Integration $integration, RepurchaseSettings $settings): CreditProvider&InventoryProvider&OrderSink&PriceProvider&ReservationProvider
    {
        if ($integration !== null && $integration->isActive() && $integration->provider === 'http' && filled($integration->config['endpoint'] ?? null)) {
            return new HttpConnector(
                (string) $integration->config['endpoint'],
                (string) ($integration->credentials['token'] ?? ''),
                (bool) ($integration->config['supports_reservations'] ?? false),
                (bool) ($integration->config['supports_orders'] ?? false),
                (bool) ($integration->config['supports_credit'] ?? false),
            );
        }

        return new SnapshotConnector($integration?->productKey() ?? 'sku', $settings->priceListKey);
    }
}
