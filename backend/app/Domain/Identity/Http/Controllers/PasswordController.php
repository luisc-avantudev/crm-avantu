<?php

namespace App\Domain\Identity\Http\Controllers;

use App\Domain\Identity\Actions\ChangeUserPassword;
use App\Domain\Identity\Http\Requests\UpdatePasswordRequest;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Response;

/**
 * @tags Mi cuenta
 */
class PasswordController extends Controller
{
    /**
     * Change my password.
     *
     * Asks for the current one, and closes the other open sessions.
     */
    public function update(UpdatePasswordRequest $request, #[CurrentUser] User $user, ChangeUserPassword $change): Response
    {
        $change->handle($user, $request->string('password')->toString(), $user->currentAccessToken());

        return response()->noContent();
    }
}
