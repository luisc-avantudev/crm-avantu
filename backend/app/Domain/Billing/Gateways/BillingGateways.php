<?php

namespace App\Domain\Billing\Gateways;

use InvalidArgumentException;

/**
 * Resolves the configured gateway (billing.gateway).
 */
final class BillingGateways
{
    /** @var array<string, class-string<BillingGateway>> */
    private const DRIVERS = [
        'manual' => ManualGateway::class,
    ];

    public function current(): BillingGateway
    {
        return $this->get((string) config('billing.gateway', 'manual'));
    }

    public function get(string $key): BillingGateway
    {
        $class = self::DRIVERS[$key] ?? throw new InvalidArgumentException("Unknown billing gateway [{$key}].");

        return app($class);
    }
}
