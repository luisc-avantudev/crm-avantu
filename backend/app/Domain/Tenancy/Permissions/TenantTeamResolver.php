<?php

namespace App\Domain\Tenancy\Permissions;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Contracts\PermissionsTeamResolver;

/**
 * spatie/laravel-permission "team" = the current tenant, always.
 *
 * The team cannot be set by hand: change the tenant context instead
 * (TenantContext::run()), so roles, RLS and the cache never disagree.
 */
class TenantTeamResolver implements PermissionsTeamResolver
{
    public function setPermissionsTeamId(int|string|Model|null $id): void
    {
        // Intentionally ignored: the team is derived from the tenant context.
    }

    public function getPermissionsTeamId(): int|string|null
    {
        return app(TenantContext::class)->id();
    }
}
