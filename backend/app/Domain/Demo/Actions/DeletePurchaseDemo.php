<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Removes the demo tenant created by LoadPurchaseDemo and everything in it
 * (every tenant table cascades from `tenants`). Only a tenant carrying the
 * demo marker in its settings is ever deleted: a real tenant cannot be
 * removed by mistake, even if someone gave it the demo slug.
 */
final class DeletePurchaseDemo
{
    /** Key in tenants.settings that marks a tenant created by the demo loader. */
    public const MARKER = 'demo_data';

    public static function isDemo(Tenant $tenant): bool
    {
        return is_array($tenant->settings[self::MARKER] ?? null);
    }

    /** @return bool false when there was no demo tenant */
    public function handle(): bool
    {
        $tenant = Tenant::query()->where('slug', LoadPurchaseDemo::SLUG)->first();
        if ($tenant === null) {
            return false;
        }
        if (! self::isDemo($tenant)) {
            throw new RuntimeException('La empresa '.LoadPurchaseDemo::SLUG.' no tiene la marca de datos demo. No se borra.');
        }

        // tenants is a platform table; the foreign keys' cascade reaches every
        // tenant table (referential actions are not filtered by RLS).
        DB::transaction(fn () => Tenant::query()->whereKey($tenant->id)->delete());

        $owner = User::query()->where('email', LoadPurchaseDemo::OWNER_EMAIL)->first();
        if ($owner !== null && ! $owner->tenants()->exists()) {
            $owner->tokens()->delete();
            $owner->delete();
        }

        return true;
    }
}
