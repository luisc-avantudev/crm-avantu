<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Adds a user to the current tenant with a role, respecting the plan's
 * user quota and the company's allowed email domains. Must run inside the
 * tenant's context.
 */
final readonly class AddUserToTenant
{
    public function __construct(private TenantContext $context) {}

    public function handle(Tenant $tenant, User $user, string $role): void
    {
        $current = $this->context->getOrFail('AddUserToTenant');

        abort_unless($current->is($tenant), 500, 'AddUserToTenant must run in the tenant\'s own context.');

        if (! $tenant->allowsEmail($user->email)) {
            throw ValidationException::withMessages(['email' => __('tenancy.email_domain_not_allowed', ['domains' => $tenant->allowedEmailDomainsLabel()])]);
        }

        if ($user->belongsToTenant($tenant)) {
            throw ValidationException::withMessages(['email' => __('tenancy.already_member')]);
        }

        $limit = $tenant->limit('users');

        if ($limit !== null && $tenant->users()->count() >= $limit) {
            throw ValidationException::withMessages(['email' => __('tenancy.user_quota_reached', ['limit' => $limit])]);
        }

        $tenant->users()->attach($user);
        $user->syncRoles([$role]);

        activity('users')
            ->performedOn($user)
            ->event('member_added')
            ->withProperties(['email' => $user->email, 'role' => $role])
            ->log('Usuario agregado a la empresa');
    }
}
