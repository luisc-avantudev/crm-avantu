<?php

namespace App\Domain\Identity\Http\Controllers;

use App\Domain\Identity\TwoFactor\TwoFactorAuthenticator;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Turn two-factor authentication on and off for the signed-in user.
 *
 * @tags Mi cuenta
 */
class TwoFactorController extends Controller
{
    public function __construct(private readonly TwoFactorAuthenticator $twoFactor) {}

    /**
     * Start enabling 2FA: returns the secret and its QR code (SVG).
     *
     * @response array{secret: string, otpauth_url: string, qr_code_svg: string}
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string', 'current_password:sanctum']]);
        $user = $this->user($request);

        if ($user->hasTwoFactorEnabled()) {
            throw ValidationException::withMessages(['password' => __('auth.two_factor_already_enabled')]);
        }

        $this->twoFactor->enable($user);

        return response()->json([
            'secret' => $user->two_factor_secret,
            'otpauth_url' => $this->twoFactor->otpauthUrl($user),
            'qr_code_svg' => $this->twoFactor->qrCodeSvg($user),
        ]);
    }

    /**
     * Confirm 2FA with a first code. Returns the recovery codes (shown only once).
     *
     * @response array{recovery_codes: list<string>}
     */
    public function confirm(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:10']]);
        $user = $this->user($request);

        $codes = $this->twoFactor->confirm($user, $request->string('code')->toString());

        if ($codes === null) {
            throw ValidationException::withMessages(['code' => __('auth.two_factor_invalid')]);
        }

        activity('auth')->causedBy($user)->event('two_factor_enabled')->log('Verificación en dos pasos activada');

        return response()->json(['recovery_codes' => $codes]);
    }

    /**
     * New recovery codes (the old ones stop working).
     *
     * @response array{recovery_codes: list<string>}
     */
    public function recoveryCodes(Request $request): JsonResponse
    {
        $request->validate(['password' => ['required', 'string', 'current_password:sanctum']]);
        $user = $this->user($request);

        abort_unless($user->hasTwoFactorEnabled(), 409, __('auth.two_factor_not_enabled'));

        return response()->json(['recovery_codes' => $this->twoFactor->regenerateRecoveryCodes($user)]);
    }

    /**
     * Turn 2FA off.
     */
    public function destroy(Request $request): Response
    {
        $request->validate(['password' => ['required', 'string', 'current_password:sanctum']]);
        $user = $this->user($request);

        $this->twoFactor->disable($user);

        activity('auth')->causedBy($user)->event('two_factor_disabled')->log('Verificación en dos pasos desactivada');

        return response()->noContent();
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
