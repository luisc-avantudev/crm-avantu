<?php

use App\Domain\Identity\Permissions;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->tenant = createTenant(['slug' => 'acme']);
    $this->owner = ownerOf($this->tenant);
    $this->member = memberOf($this->tenant);
    $this->new = 'una-clave-nueva-123';
});

it('changes my own password and closes only my other sessions', function () {
    $this->member->createToken('otro equipo');
    $token = $this->member->createToken('web')->plainTextToken;

    $this->withToken($token)->putJson('/api/me/password', [
        'current_password' => 'password', 'password' => $this->new, 'password_confirmation' => $this->new,
    ])->assertNoContent();

    expect(Hash::check($this->new, $this->member->fresh()->password))->toBeTrue()
        ->and($this->member->tokens()->pluck('name')->all())->toBe(['web']);
});

it('explains why my new password is not accepted', function (array $change, string $field, string $message) {
    Sanctum::actingAs($this->member);

    $this->putJson('/api/me/password', $change + ['current_password' => 'password', 'password' => $this->new, 'password_confirmation' => $this->new])
        ->assertUnprocessable()->assertJsonValidationErrors([$field => $message]);

    expect(Hash::check('password', $this->member->fresh()->password))->toBeTrue();
})->with([
    'wrong current' => [['current_password' => 'otra'], 'current_password', 'La contraseña es incorrecta.'],
    'mismatch' => [['password_confirmation' => 'distinta'], 'password', 'Las contraseñas nuevas no coinciden.'],
    'same' => [['password' => 'password', 'password_confirmation' => 'password'], 'password', 'La contraseña nueva debe ser distinta de la actual.'],
    'short' => [['password' => 'corta', 'password_confirmation' => 'corta'], 'password', 'La contraseña debe tener entre 8 y 255 caracteres.'],
]);

it('lets a company administrator set a new password, closing the sessions', function () {
    $this->member->createToken('web');
    $url = "/api/users/{$this->member->id}";

    actingInTenant(memberOf($this->tenant, Permissions::ROLE_ADMIN), $this->tenant)->patchJson($url, ['password' => 'corta'])
        ->assertUnprocessable()->assertJsonValidationErrors(['password' => 'La contraseña debe tener entre 8 y 255 caracteres.']);
    $this->patchJson($url, ['password' => $this->new])->assertOk();

    expect(Hash::check($this->new, $this->member->fresh()->password))->toBeTrue()
        ->and($this->member->tokens()->count())->toBe(0);
    $log = $this->getJson('/api/audit-log')->assertOk();
    expect($log->json('data.*.event'))->toContain('password_changed')
        ->and($log->getContent())->not->toContain($this->new);

    // An administrator can't take over an owner, and nobody skips their own current password.
    $this->patchJson("/api/users/{$this->owner->id}", ['password' => $this->new])->assertForbidden();
    actingInTenant($this->owner, $this->tenant)->patchJson("/api/users/{$this->owner->id}", ['password' => $this->new])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    actingInTenant($this->member, $this->tenant)->patchJson($url, ['password' => $this->new])->assertForbidden();
});

it('leaves the password of a shared account to the platform administrator', function () {
    createTenant(['slug' => 'otra'])->users()->attach($this->member);

    actingInTenant($this->owner, $this->tenant)->patchJson("/api/users/{$this->member->id}", ['password' => $this->new])
        ->assertUnprocessable()->assertJsonValidationErrors('password');

    $admin = User::factory()->superadmin()->create();
    Sanctum::actingAs($admin);
    $this->patchJson("/api/admin/users/{$this->member->id}", ['password' => $this->new])->assertOk();
    $this->patchJson("/api/admin/users/{$admin->id}", ['password' => $this->new])->assertUnprocessable()->assertJsonValidationErrors('password');

    expect(Hash::check($this->new, $this->member->fresh()->password))->toBeTrue();
});
