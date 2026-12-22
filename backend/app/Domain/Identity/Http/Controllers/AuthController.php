<?php

namespace App\Domain\Identity\Http\Controllers;

use App\Domain\Identity\Http\Requests\LoginRequest;
use App\Domain\Identity\Http\Requests\TwoFactorChallengeRequest;
use App\Domain\Identity\Http\Resources\MeResource;
use App\Domain\Identity\TwoFactor\TwoFactorAuthenticator;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Token authentication (Sanctum) with optional TOTP second factor.
 *
 * @tags Autenticación
 */
class AuthController extends Controller
{
    private const CHALLENGE_TTL_MINUTES = 5;

    /**
     * Sign in.
     *
     * Returns a token, or a `challenge` when the user has 2FA on: send it to
     * `/auth/two-factor-challenge` with the code to get the token.
     *
     * @unauthenticated
     *
     * @response array{two_factor: bool, challenge?: string, token?: string, user?: MeResource}
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $user = User::query()->where('email', Str::lower($request->string('email')->toString()))->first();

        if ($user === null || ! Hash::check($request->string('password')->toString(), $user->password)) {
            activity('auth')
                ->event('login_failed')
                ->withProperties(['email' => $request->string('email')->toString(), 'ip' => $request->ip()])
                ->log('Intento de ingreso fallido');

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        $this->ensureActive($user);

        if ($user->hasTwoFactorEnabled()) {
            $challenge = Str::random(64);
            Cache::put($this->challengeKey($challenge), [
                'user_id' => $user->id,
                'device_name' => $request->input('device_name'),
            ], now()->addMinutes(self::CHALLENGE_TTL_MINUTES));

            return response()->json(['two_factor' => true, 'challenge' => $challenge]);
        }

        return $this->issueToken($user, $request);
    }

    /**
     * Complete a sign-in with a 2FA code or a recovery code.
     *
     * @unauthenticated
     *
     * @response array{two_factor: bool, token: string, user: MeResource}
     */
    public function twoFactorChallenge(TwoFactorChallengeRequest $request, TwoFactorAuthenticator $twoFactor): JsonResponse
    {
        $key = $this->challengeKey($request->string('challenge')->toString());
        /** @var array{user_id: int, device_name: string|null}|null $pending */
        $pending = Cache::get($key);
        $user = $pending === null ? null : User::query()->find($pending['user_id']);

        if ($pending === null || $user === null) {
            throw ValidationException::withMessages(['challenge' => __('auth.two_factor_expired')]);
        }

        $valid = $request->filled('code')
            ? $twoFactor->verifyCode($user, $request->string('code')->toString())
            : $twoFactor->useRecoveryCode($user, $request->string('recovery_code')->toString());

        if (! $valid) {
            activity('auth')
                ->causedBy($user)
                ->event('two_factor_failed')
                ->withProperties(['ip' => $request->ip()])
                ->log('Código de verificación incorrecto');

            throw ValidationException::withMessages([$request->filled('code') ? 'code' : 'recovery_code' => __('auth.two_factor_invalid')]);
        }

        Cache::forget($key);

        if ($pending['device_name'] !== null) {
            $request->merge(['device_name' => $pending['device_name']]);
        }

        return $this->issueToken($user, $request);
    }

    /**
     * Sign out (revokes the current token).
     */
    public function logout(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $user->currentAccessToken()->delete();

        return response()->noContent();
    }

    private function issueToken(User $user, Request $request): JsonResponse
    {
        $this->ensureActive($user);

        $token = $user->createToken($request->string('device_name', 'web')->toString() ?: 'web')->plainTextToken;

        activity('auth')
            ->causedBy($user)
            ->event('login')
            ->withProperties(['ip' => $request->ip(), 'user_agent' => (string) $request->userAgent()])
            ->log('Ingreso');

        return response()->json([
            'two_factor' => false,
            'token' => $token,
            'user' => new MeResource($user),
        ]);
    }

    /**
     * Checked after the password, so it does not reveal which accounts exist.
     */
    private function ensureActive(User $user): void
    {
        if (! $user->isActive()) {
            throw ValidationException::withMessages(['email' => __('auth.deactivated')]);
        }
    }

    private function challengeKey(string $challenge): string
    {
        return 'login-challenge:'.hash('sha256', $challenge);
    }
}
