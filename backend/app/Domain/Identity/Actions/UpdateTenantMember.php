<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Communications\Models\WhatsAppConversation;
use App\Domain\Identity\Permissions;
use App\Domain\Identity\TenantOwners;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Changes a member's role in the current tenant, or turns their access to it
 * on or off. Must run inside the tenant's context.
 */
final readonly class UpdateTenantMember
{
    public function __construct(private TenantContext $context, private TenantOwners $owners) {}

    public function handle(User $member, ?string $role = null, ?bool $active = null): void
    {
        $tenant = $this->context->getOrFail('UpdateTenantMember');
        // Roles are per tenant: never reuse ones loaded for another tenant.
        $member->unsetRelation('roles')->unsetRelation('permissions');

        $losesOwner = $role !== null && $role !== Permissions::ROLE_OWNER;
        if (($losesOwner || $active === false) && $this->owners->isLast($tenant, $member)) {
            throw ValidationException::withMessages([$losesOwner ? 'role' : 'active' => __('tenancy.last_owner')]);
        }

        if ($role !== null && $member->getRoleNames()->all() !== [$role]) {
            $member->syncRoles([$role]);

            activity('users')
                ->performedOn($member)
                ->event('role_changed')
                ->withProperties(['email' => $member->email, 'role' => $role])
                ->log('Rol de usuario actualizado');
        }

        if ($active !== null && $active !== $member->isActiveIn($tenant)) {
            $tenant->users()->updateExistingPivot($member->id, ['deactivated_at' => $active ? null : now()]);

            if (! $active) {
                // Their conversations go back to the ones nobody answers.
                WhatsAppConversation::query()->where('assigned_to', $member->id)->update(['assigned_to' => null]);
            }

            activity('users')
                ->performedOn($member)
                ->event($active ? 'member_activated' : 'member_deactivated')
                ->withProperties(['email' => $member->email])
                ->log($active ? 'Acceso de usuario reactivado' : 'Acceso de usuario desactivado');
        }
    }
}
