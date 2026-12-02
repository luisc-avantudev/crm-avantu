<?php

namespace App\Domain\Tenancy\Events;

use App\Domain\Tenancy\Models\Tenant;

/**
 * Dispatched every time the current tenant changes (including to "none").
 * Listeners reset anything that is cached per tenant.
 */
final readonly class TenantContextChanged
{
    public function __construct(
        public ?Tenant $tenant,
        public ?Tenant $previous,
    ) {}
}
