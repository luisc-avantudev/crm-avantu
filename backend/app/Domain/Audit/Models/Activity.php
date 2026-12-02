<?php

namespace App\Domain\Audit\Models;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Activitylog\Models\Activity as BaseActivity;

/**
 * Audit log entry. Entries written inside a tenant context belong to that
 * tenant; entries written outside one (logins, superadmin actions) are
 * platform entries with tenant_id NULL. RLS enforces the same split.
 *
 * @property int|null $tenant_id
 */
class Activity extends BaseActivity
{
    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $tenantId = app(TenantContext::class)->id();
            $column = $query->getModel()->qualifyColumn('tenant_id');

            $tenantId === null ? $query->whereNull($column) : $query->where($column, $tenantId);
        });

        static::creating(function (self $activity): void {
            $activity->tenant_id = app(TenantContext::class)->id();
        });
    }
}
