<?php

namespace App\Domain\Identity\TwoFactor;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP two-factor authentication (Google Authenticator, 1Password, Authy...).
 *
 * Flow: enable() stores an unconfirmed secret and returns the QR code;
 * confirm() checks a first code and turns 2FA on; from then on login asks
 * for a code or a single-use recovery code.
 */
final readonly class TwoFactorAuthenticator
{
    private const RECOVERY_CODES = 8;

    public function __construct(
        private Google2FA $engine,
        private Cache $cache,
    ) {}

    public function enable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => $this->engine->generateSecretKey(32),
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    /**
     * Confirms the pending secret with a first code. Returns the recovery codes, or null if the code is wrong.
     *
     * @return list<string>|null
     */
    public function confirm(User $user, string $code): ?array
    {
        if ($user->two_factor_secret === null || $user->two_factor_confirmed_at !== null || ! $this->verifyCode($user, $code)) {
            return null;
        }

        $codes = $this->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_recovery_codes' => $codes,
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    /**
     * @return list<string>
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = $this->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $codes])->save();

        return $codes;
    }

    /**
     * Checks a TOTP code. A code can only be used once (replay protection).
     */
    public function verifyCode(User $user, string $code): bool
    {
        $secret = $user->two_factor_secret;
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if ($secret === null || preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        $cacheKey = "2fa:last-timestamp:{$user->id}";
        /** @var int|null $last */
        $last = $this->cache->get($cacheKey);
        // Time window from the app clock (testable with Carbon), not time().
        $now = intdiv(now()->getTimestamp(), $this->engine->getKeyRegeneration());
        $timestamp = $this->engine->verifyKeyNewer($secret, $code, $last, 1, $now);

        if ($timestamp === false) {
            return false;
        }

        $this->cache->put($cacheKey, $timestamp === true ? $now : $timestamp, now()->addMinutes(5));

        return true;
    }

    /**
     * Uses (and burns) a recovery code.
     */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $codes = new Collection($user->two_factor_recovery_codes ?? []);
        $code = trim($code);
        $match = $codes->first(fn (string $stored) => hash_equals($stored, $code));

        if ($match === null) {
            return false;
        }

        $user->forceFill(['two_factor_recovery_codes' => $codes->reject(fn ($stored) => $stored === $match)->values()->all()])->save();

        return true;
    }

    public function otpauthUrl(User $user): string
    {
        return $this->engine->getQRCodeUrl((string) config('app.name'), $user->email, (string) $user->two_factor_secret);
    }

    public function qrCodeSvg(User $user): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(192, 0), new SvgImageBackEnd));

        return $writer->writeString($this->otpauthUrl($user));
    }

    /**
     * @return list<string>
     */
    private function generateRecoveryCodes(): array
    {
        $codes = [];

        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $codes[] = Str::lower(Str::random(5).'-'.Str::random(5));
        }

        return $codes;
    }
}
