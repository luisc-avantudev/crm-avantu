<?php

use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The pets features in Comunicaciones (species and life stage filters, the
 * {{mascota}} variable) now belong to the `mascotas` module. Turn it on for the
 * tenants that already use them: the ones with the Retail mascotas pack or a
 * Mascotas object. A module the superadmin already set by hand is left as is.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('tenants')->get(['id', 'industry_pack', 'features']) as $tenant) {
            $features = is_string($tenant->features) ? (array) json_decode($tenant->features, true) : [];
            if (array_key_exists('mascotas', $features)) {
                continue;
            }
            if ($tenant->industry_pack !== 'retail-mascotas' && ! $this->hasPets((int) $tenant->id)) {
                continue;
            }
            $features['mascotas'] = true;
            DB::table('tenants')->where('id', $tenant->id)->update(['features' => json_encode($features)]);
        }
    }

    public function down(): void
    {
        // Leaves the overrides: without the module key they are simply ignored.
    }

    /** custom_object_types is under forced RLS: look inside the tenant. */
    private function hasPets(int $tenantId): bool
    {
        return DB::transaction(function () use ($tenantId): bool {
            DB::statement('SELECT set_config(?, ?, true)', [TenantContext::SETTING, (string) $tenantId]);

            return DB::table('custom_object_types')->where('tenant_id', $tenantId)->where('key', 'mascotas')->exists();
        });
    }
};
