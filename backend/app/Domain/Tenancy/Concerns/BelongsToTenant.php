<?php

namespace App\Domain\Tenancy\Concerns;

use App\Domain\Tenancy\Exceptions\MissingTenantContext;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * First isolation layer for tenant-owned models (the second one is RLS).
 *
 *  - Every query is filtered by the current tenant. Without a tenant
 *    context the query matches nothing.
 *  - New records take the current tenant; creating one without a context
 *    throws, and so does creating one for a different tenant.
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $column = $query->getModel()->qualifyColumn('tenant_id');
            $tenantId = app(TenantContext::class)->id();

            $tenantId === null
                ? $query->whereRaw('1 = 0')
                : $query->where($column, $tenantId);
        });

        static::creating(function (Model $model): void {
            $tenantId = app(TenantContext::class)->id()
                ?? throw MissingTenantContext::for('create '.$model::class);

            if ($model->getAttribute('tenant_id') !== null && (int) $model->getAttribute('tenant_id') !== $tenantId) {
                throw new MissingTenantContext('Cannot create '.$model::class.' for a tenant other than the current one.');
            }

            $model->setAttribute('tenant_id', $tenantId);
        });
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
