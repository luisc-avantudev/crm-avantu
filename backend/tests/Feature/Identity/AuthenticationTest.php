<?php

use App\Domain\Audit\Models\Activity;
use App\Models\User;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use PragmaRX\Google2FA\Google2FA;

it('signs in with email and password and returns a token', function () {
    $tenant = createTenant(['slug' => 'acme']);
    $user = ownerOf($tenant);

    $response = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
        ->assertOk()
        ->assertJsonPath('two_factor', false)
        ->assertJsonPath('user.email', $user->email)
        ->assertJsonPath('user.tenants.0.slug', 'acme');

    $this->withToken($response->json('token'))->getJson('/api/me')->assertOk()->assertJsonPath('data.id', $user->id);
});

it('rejects a wrong password and records it', function () {
    $user = User::factory()->create();

    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    expect(Activity::query()->where('event', 'login_failed')->exists())->toBeTrue();
});

it('throttles repeated sign-in attempts', function () {
    $user = User::factory()->create();

    foreach (range(1, 5) as $_) {
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
    }

    $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertTooManyRequests();
});

it('revokes the token on logout', function () {
    $user = User::factory()->create();
    $token = $user->createToken('web')->plainTextToken;

    $this->withToken($token)->postJson('/api/auth/logout')->assertNoContent();

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

/**
 * The TOTP code for the app clock (which the tests can move).
 */
function totp(Google2FA $engine, string $secret): string
{
    return $engine->oathTotp($secret, intdiv(now()->getTimestamp(), $engine->getKeyRegeneration()));
}

describe('two-factor authentication', function () {
    beforeEach(function () {
        $this->user = User::factory()->create();
        $this->engine = new Google2FA;
    });

    function enableTwoFactor(User $user, Google2FA $engine): array
    {
        Sanctum::actingAs($user);

        $secret = test()->postJson('/api/me/two-factor', ['password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['secret', 'otpauth_url', 'qr_code_svg'])
            ->json('secret');

        $codes = test()->postJson('/api/me/two-factor/confirm', ['code' => totp($engine, $secret)])
            ->assertOk()
            ->json('recovery_codes');

        app('auth')->forgetGuards();

        return [$secret, $codes];
    }

    it('is enabled with a QR code and confirmed with a first code', function () {
        [, $codes] = enableTwoFactor($this->user, $this->engine);

        expect($codes)->toHaveCount(8)
            ->and($this->user->fresh()?->hasTwoFactorEnabled())->toBeTrue();
    });

    it('rejects a wrong confirmation code', function () {
        Sanctum::actingAs($this->user);
        $this->postJson('/api/me/two-factor', ['password' => 'password'])->assertOk();

        $this->postJson('/api/me/two-factor/confirm', ['code' => '000000'])->assertUnprocessable();

        expect($this->user->fresh()?->hasTwoFactorEnabled())->toBeFalse();
    });

    it('asks for the code at sign in and then issues the token', function () {
        [$secret] = enableTwoFactor($this->user, $this->engine);
        // The confirmation already used the current code: wait for the next window.
        $this->travel(31)->seconds();

        $challenge = $this->postJson('/api/auth/login', ['email' => $this->user->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('two_factor', true)
            ->assertJsonMissingPath('token')
            ->json('challenge');

        $this->postJson('/api/auth/two-factor-challenge', ['challenge' => $challenge, 'code' => '123456'])
            ->assertUnprocessable();

        $code = totp($this->engine, $secret);

        $this->postJson('/api/auth/two-factor-challenge', ['challenge' => $challenge, 'code' => $code])
            ->assertOk()
            ->assertJsonStructure(['token']);

        // The challenge is single use.
        $this->postJson('/api/auth/two-factor-challenge', ['challenge' => $challenge, 'code' => $code])
            ->assertUnprocessable();
    });

    it('accepts each recovery code only once', function () {
        [, $codes] = enableTwoFactor($this->user, $this->engine);

        $login = fn () => $this->postJson('/api/auth/login', ['email' => $this->user->email, 'password' => 'password'])->json('challenge');

        $this->postJson('/api/auth/two-factor-challenge', ['challenge' => $login(), 'recovery_code' => $codes[0]])->assertOk();
        $this->postJson('/api/auth/two-factor-challenge', ['challenge' => $login(), 'recovery_code' => $codes[0]])->assertUnprocessable();
    });

    it('is turned off with the password', function () {
        enableTwoFactor($this->user, $this->engine);
        Sanctum::actingAs($this->user->fresh());

        $this->postJson('/api/me/two-factor/disable', ['password' => 'wrong'])->assertUnprocessable();
        $this->postJson('/api/me/two-factor/disable', ['password' => 'password'])->assertNoContent();

        expect($this->user->fresh()?->hasTwoFactorEnabled())->toBeFalse();
    });
});
