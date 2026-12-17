<?php

namespace App\Domain\Accounts\Support;

use Laravel\Pennant\Feature;

/**
 * The `mascotas` module (config/plans.php): pets features that only make sense
 * for pet stores, such as the species and life stage filters and the
 * {{mascota}} variable in Comunicaciones. The Retail mascotas pack turns it
 * on; the superadmin can turn it on or off per tenant.
 */
final class Pets
{
    public const MODULE = 'mascotas';

    /** Whether the tenant in context has the module. */
    public static function enabled(): bool
    {
        return Feature::active(self::MODULE);
    }
}
