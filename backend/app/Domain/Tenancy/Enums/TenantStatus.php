<?php

namespace App\Domain\Tenancy\Enums;

enum TenantStatus: string
{
    case Trial = 'trial';
    case Active = 'active';
    case Suspended = 'suspended';

    /**
     * Whether the tenant's users may use the application.
     */
    public function isOperational(): bool
    {
        return $this !== self::Suspended;
    }
}
