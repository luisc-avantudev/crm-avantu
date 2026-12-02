<?php

namespace Tests\Support;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Tenancy\Database\TenantRls;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tenant-owned table that exists only in tests, built exactly like a
 * business table must be (tenant_id + BelongsToTenant + TenantRls).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 */
class IsolationProbe extends Model
{
    use BelongsToTenant;

    protected $table = 'isolation_probes';

    protected $guarded = [];

    /**
     * Creates the table with the schema owner (crm_owner) if it is missing.
     */
    public static function ensureTable(): void
    {
        $owner = DB::connection('pgsql_migrations');

        if ($owner->getSchemaBuilder()->hasTable('isolation_probes')) {
            return;
        }

        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_migrations');

        try {
            Schema::create('isolation_probes', function ($table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->string('name');
                $table->timestamps();
            });

            TenantRls::enable('isolation_probes');
        } finally {
            DB::setDefaultConnection($default);
        }
    }
}
