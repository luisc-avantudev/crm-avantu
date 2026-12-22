<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Communications\Models\WhatsAppConversation;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Removes a user from the current tenant (the user account stays).
 */
final readonly class RemoveUserFromTenant
{
    public function __construct(private TenantContext $context) {}

    public function handle(User $user): void
    {
        $tenant = $this->context->getOrFail('RemoveUserFromTenant');

        if ($user->hasRole(Permissions::ROLE_OWNER)
            && User::role(Permissions::ROLE_OWNER)->whereHas('tenants', fn ($q) => $q->whereKey($tenant->id))->count() <= 1) {
            throw ValidationException::withMessages(['user' => __('tenancy.last_owner')]);
        }

        $user->syncRoles([]);
        $user->syncPermissions([]);
        $tenant->users()->detach($user);
        // Their conversations go back to the ones nobody answers.
        WhatsAppConversation::query()->where('assigned_to', $user->id)->update(['assigned_to' => null]);

        activity('users')
            ->performedOn($user)
            ->event('member_removed')
            ->withProperties(['email' => $user->email])
            ->log('Usuario retirado de la empresa');
    }
}
