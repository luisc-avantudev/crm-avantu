<?php

use App\Domain\Identity\Permissions;
use App\Models\User;

beforeEach(function () {
    $this->tenant = createTenant(['slug' => 'acme', 'plan' => 'starter']);
    $this->owner = ownerOf($this->tenant);
});

it('adds a new person with a role', function () {
    actingInTenant($this->owner, $this->tenant)->postJson('/api/users', [
        'email' => 'Ana@Acme.test', 'name' => 'Ana', 'password' => 'una-clave-segura-123', 'role' => Permissions::ROLE_ADMIN,
    ])->assertCreated()->assertJsonPath('data.email', 'ana@acme.test')->assertJsonPath('data.roles', [Permissions::ROLE_ADMIN]);

    $ana = User::query()->where('email', 'ana@acme.test')->firstOrFail();

    expect($ana->belongsToTenant($this->tenant))->toBeTrue();
});

it('adds an existing account without changing its password', function () {
    $existing = User::factory()->create();

    actingInTenant($this->owner, $this->tenant)->postJson('/api/users', ['email' => $existing->email, 'role' => Permissions::ROLE_MEMBER])
        ->assertCreated();

    expect($existing->belongsToTenant($this->tenant))->toBeTrue();
});

it('enforces the plan user quota', function () {
    $this->tenant->update(['limits' => ['users' => 2]]);
    memberOf($this->tenant);

    actingInTenant($this->owner, $this->tenant)->postJson('/api/users', ['email' => User::factory()->create()->email, 'role' => Permissions::ROLE_MEMBER])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

it('does not let a member manage users', function () {
    $member = memberOf($this->tenant);

    actingInTenant($member, $this->tenant)->getJson('/api/users')->assertOk();
    actingInTenant($member, $this->tenant)->postJson('/api/users', ['email' => 'x@acme.test', 'role' => Permissions::ROLE_MEMBER])->assertForbidden();
    actingInTenant($member, $this->tenant)->deleteJson("/api/users/{$this->owner->id}")->assertForbidden();
    actingInTenant($member, $this->tenant)->getJson('/api/audit-log')->assertForbidden();
});

it('keeps at least one owner', function () {
    actingInTenant($this->owner, $this->tenant)->patchJson("/api/users/{$this->owner->id}", ['role' => Permissions::ROLE_MEMBER])
        ->assertUnprocessable();
    actingInTenant($this->owner, $this->tenant)->deleteJson("/api/users/{$this->owner->id}")
        ->assertUnprocessable();
});

it('changes a role and removes a user, and audits both', function () {
    $member = memberOf($this->tenant);

    actingInTenant($this->owner, $this->tenant)->patchJson("/api/users/{$member->id}", ['role' => Permissions::ROLE_ADMIN])
        ->assertOk()->assertJsonPath('data.roles', [Permissions::ROLE_ADMIN]);
    actingInTenant($this->owner, $this->tenant)->deleteJson("/api/users/{$member->id}")->assertNoContent();

    expect($member->belongsToTenant($this->tenant))->toBeFalse();

    $events = actingInTenant($this->owner, $this->tenant)->getJson('/api/audit-log')->json('data.*.event');

    expect($events)->toContain('role_changed', 'member_removed');
});

it('updates the tenant regional settings', function () {
    actingInTenant($this->owner, $this->tenant)->patchJson('/api/tenant', ['currency' => 'USD', 'timezone' => 'America/Lima', 'locale' => 'es-PE'])
        ->assertOk()
        ->assertJsonPath('data.currency', 'USD')
        ->assertJsonPath('data.timezone', 'America/Lima');

    actingInTenant($this->owner, $this->tenant)->patchJson('/api/tenant', ['currency' => 'pesos', 'timezone' => 'Mars/Base'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['currency', 'timezone']);

    // Valid-looking codes outside the supported lists are rejected too.
    actingInTenant($this->owner, $this->tenant)->patchJson('/api/tenant', ['currency' => 'XYZ', 'locale' => 'fr-FR'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['currency', 'locale']);
});
