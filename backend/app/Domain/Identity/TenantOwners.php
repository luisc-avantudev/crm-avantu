<?php

namespace App\Domain\Identity;

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;

/**
 * Rules about a company's owners. Must run inside the tenant's context.
 */
final class TenantOwners
{
    /**
     * Whether the user is the only owner who can still enter the company.
     */
    public function isLast(Tenant $tenant, User $user): bool
    {
        $owners = User::role(Permissions::ROLE_OWNER)
            ->whereNull('users.deactivated_at')
            ->whereHas('tenants', fn ($query) => $query->whereKey($tenant->id)->whereNull('tenant_user.deactivated_at'))
            ->pluck('users.id');

        return $owners->all() === [$user->id];
    }

    /**
     * Only an owner (or platform support) may add, change or remove an owner:
     * an administrator can't take the company over or lock its owner out.
     */
    public function authorize(User $actor, ?User $member = null, ?string $role = null): void
    {
        $touchesOwner = $role === Permissions::ROLE_OWNER || ($member?->hasRole(Permissions::ROLE_OWNER) ?? false);

        abort_if($touchesOwner && ! $actor->is_superadmin && ! $actor->hasRole(Permissions::ROLE_OWNER), 403, __('tenancy.only_owner_manages_owners'));
    }
}
