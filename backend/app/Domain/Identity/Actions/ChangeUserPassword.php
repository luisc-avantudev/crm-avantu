<?php

namespace App\Domain\Identity\Actions;

use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sets a new password and closes the account's open sessions, except the one
 * that made the change when the person changes their own.
 */
final readonly class ChangeUserPassword
{
    public function handle(User $user, string $password, mixed $currentToken = null): void
    {
        $user->forceFill(['password' => $password])->save();

        $user->tokens()
            ->when($currentToken instanceof PersonalAccessToken, fn ($query) => $query->whereKeyNot($currentToken->getKey()))
            ->delete();

        activity('users')
            ->performedOn($user)
            ->event('password_changed')
            ->withProperties(['email' => $user->email])
            ->log('Contraseña cambiada');
    }
}
