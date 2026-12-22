<?php

namespace App\Domain\Identity\Actions;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Changes the name or email of an account. The account is one for every
 * company the person belongs to, so a new email must be allowed in all of them.
 */
final readonly class UpdateUserAccount
{
    /**
     * @param  array{name?: string, email?: string}  $data
     */
    public function handle(User $user, array $data): void
    {
        $user->fill($data);

        if (! $user->isDirty(['name', 'email'])) {
            return;
        }

        // Superadmins enter every company, whatever their email.
        if ($user->isDirty('email') && ! $user->is_superadmin) {
            foreach ($user->tenants()->orderBy('name')->get() as $tenant) {
                if (! $tenant->allowsEmail($user->email)) {
                    throw ValidationException::withMessages(['email' => __('tenancy.email_domain_not_allowed_in', [
                        'company' => $tenant->name,
                        'domains' => $tenant->allowedEmailDomainsLabel(),
                    ])]);
                }
            }
        }

        $changes = [];
        foreach (array_keys($user->getDirty()) as $field) {
            $changes[$field] = ['old' => $user->getOriginal($field), 'new' => $user->getAttribute($field)];
        }

        $user->save();

        activity('users')
            ->performedOn($user)
            ->event('user_updated')
            ->withProperties(['email' => $user->email, 'changes' => $changes])
            ->log('Datos de usuario actualizados');
    }
}
