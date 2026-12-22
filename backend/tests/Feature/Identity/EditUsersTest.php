<?php

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->tenant = createTenant(['slug' => 'acme', 'plan' => 'starter']);
    $this->owner = ownerOf($this->tenant);
    $this->member = memberOf($this->tenant);
});

it('edits name, email, role and access in one go, and audits it', function () {
    actingInTenant($this->owner, $this->tenant)->patchJson("/api/users/{$this->member->id}", [
        'name' => 'Ana Pérez', 'email' => ' Ana@Acme.test ', 'role' => Permissions::ROLE_ADMIN, 'active' => false,
    ])->assertOk()
        ->assertJsonPath('data.name', 'Ana Pérez')
        ->assertJsonPath('data.email', 'ana@acme.test')
        ->assertJsonPath('data.roles', [Permissions::ROLE_ADMIN])
        ->assertJsonPath('data.active', false);

    $events = $this->getJson('/api/audit-log')->json('data.*.event');
    expect($events)->toContain('user_updated', 'role_changed', 'member_deactivated');
});

it('rejects an email that is taken, invalid or outside the company domains', function () {
    $url = "/api/users/{$this->member->id}";
    actingInTenant($this->owner, $this->tenant)->patchJson($url, ['email' => strtoupper($this->owner->email)])
        ->assertUnprocessable()->assertJsonValidationErrors(['email' => 'Ya hay otra cuenta con ese correo.']);
    $this->patchJson($url, ['email' => 'no-es-correo'])->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->patchJson($url, ['name' => ''])->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->owner->update(['email' => 'duena@acme.co']);
    $this->member->update(['email' => 'ana@acme.co']);
    $this->tenant->update(['allowed_email_domains' => ['acme.co']]);
    $this->patchJson($url, ['email' => 'ana@gmail.com', 'role' => Permissions::ROLE_ADMIN])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    $this->patchJson($url, ['email' => 'ana.perez@acme.co'])->assertOk();

    expect($this->member->fresh()->email)->toBe('ana.perez@acme.co');
});

it('turns access to one company off and on again', function () {
    $other = createTenant(['slug' => 'otra']);
    $other->users()->attach($this->member);
    $url = "/api/users/{$this->member->id}";

    actingInTenant($this->owner, $this->tenant)->patchJson($url, ['active' => false])->assertOk();

    actingInTenant($this->member, $this->tenant)->getJson('/api/tenant')->assertForbidden()
        ->assertJsonPath('message', 'Tu acceso a esta empresa está desactivado. Habla con su administrador.');
    expect($this->getJson('/api/me')->assertOk()->json('data.tenants.*.slug'))->toBe(['otra']);
    actingInTenant($this->member, $other)->getJson('/api/tenant')->assertOk();

    actingInTenant($this->owner, $this->tenant)->patchJson($url, ['active' => true])->assertOk()->assertJsonPath('data.active', true);
    actingInTenant($this->member, $this->tenant)->getJson('/api/tenant')->assertOk();
});

it('never leaves the company without an owner who can enter', function () {
    $second = memberOf($this->tenant, Permissions::ROLE_OWNER);

    actingInTenant($this->owner, $this->tenant)->patchJson("/api/users/{$this->owner->id}", ['active' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('active');
    $this->patchJson("/api/users/{$second->id}", ['active' => false])->assertOk();
    // The other owner is off, so this one is the last.
    $this->patchJson("/api/users/{$this->owner->id}", ['role' => Permissions::ROLE_MEMBER])->assertUnprocessable();
    $this->deleteJson("/api/users/{$this->owner->id}")->assertUnprocessable();
});

it('lets only owners manage owners, and members edit nobody', function () {
    $admin = memberOf($this->tenant, Permissions::ROLE_ADMIN);
    $url = "/api/users/{$this->owner->id}";

    actingInTenant($admin, $this->tenant)->patchJson("/api/users/{$this->member->id}", ['name' => 'Ana'])->assertOk();
    $this->patchJson($url, ['email' => 'otro@acme.test'])->assertForbidden();
    $this->patchJson($url, ['active' => false])->assertForbidden();
    $this->deleteJson($url)->assertForbidden();
    $this->patchJson("/api/users/{$admin->id}", ['role' => Permissions::ROLE_OWNER])->assertForbidden();
    $this->postJson('/api/users', ['email' => User::factory()->create()->email, 'role' => Permissions::ROLE_OWNER])->assertForbidden();

    actingInTenant($this->member, $this->tenant)->patchJson("/api/users/{$this->member->id}", ['name' => 'Yo'])->assertForbidden();
});

it('locks the name and email of an account used in another company', function () {
    $other = createTenant(['slug' => 'otra']);
    $other->users()->attach($this->member);
    $url = "/api/users/{$this->member->id}";

    actingInTenant($this->owner, $this->tenant)->patchJson($url, ['email' => 'robo@acme.test'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
    // The same name and email, with a new role, is fine.
    $this->patchJson($url, ['name' => $this->member->name, 'email' => $this->member->email, 'role' => Permissions::ROLE_ADMIN])
        ->assertOk()->assertJsonPath('data.shared_account', true);

    // Someone who is not in this company is a 404.
    $this->patchJson('/api/users/'.ownerOf($other)->id, ['name' => 'X'])->assertNotFound();
});

it('lets the platform administrator edit an account and its roles', function () {
    $other = createTenant(['slug' => 'otra', 'name' => 'Otra']);
    app(TenantContext::class)->run($other, function () use ($other) {
        $other->users()->attach($this->member);
        $this->member->unsetRelation('roles')->assignRole(Permissions::ROLE_MEMBER);
    });
    Sanctum::actingAs(User::factory()->superadmin()->create());

    $response = $this->patchJson("/api/admin/users/{$this->member->id}", [
        'name' => 'Ana', 'email' => 'ana@nueva.test',
        'tenants' => [['id' => $other->id, 'role' => Permissions::ROLE_ADMIN], ['id' => $this->tenant->id, 'active' => false]],
    ])->assertOk()->assertJsonPath('data.email', 'ana@nueva.test');

    $rows = collect($response->json('data.tenants'))->keyBy('id');
    expect($rows[$other->id])->toMatchArray(['role' => Permissions::ROLE_ADMIN, 'active' => true])
        ->and($rows[$this->tenant->id])->toMatchArray(['role' => Permissions::ROLE_MEMBER, 'active' => false]);

    $listed = collect($this->getJson('/api/admin/users?per_page=100')->json('data'))->firstWhere('id', $this->member->id);
    expect($listed['tenants'])->toBe($response->json('data.tenants'));
});

it('applies every company rule to the platform administrator, and saves nothing on error', function () {
    $this->tenant->update(['name' => 'Acme', 'allowed_email_domains' => ['acme.co']]);
    $stranger = createTenant();
    $admin = User::factory()->superadmin()->create();
    Sanctum::actingAs($admin);

    $this->patchJson("/api/admin/users/{$this->member->id}", ['email' => 'ana@gmail.com'])
        ->assertUnprocessable()->assertJsonValidationErrors(['email' => 'Acme solo permite usuarios con correo @acme.co.']);
    $this->patchJson("/api/admin/users/{$this->owner->id}", ['name' => 'Cambiado', 'tenants' => [['id' => $this->tenant->id, 'role' => Permissions::ROLE_MEMBER]]])
        ->assertUnprocessable()->assertJsonValidationErrors('tenants.0.role');
    $this->patchJson("/api/admin/users/{$this->owner->id}", ['tenants' => [['id' => $this->tenant->id, 'role' => 'inventado']]])
        ->assertUnprocessable()->assertJsonValidationErrors('tenants.0.role');
    $this->patchJson("/api/admin/users/{$this->owner->id}", ['tenants' => [['id' => $stranger->id, 'role' => Permissions::ROLE_ADMIN]]])
        ->assertUnprocessable()->assertJsonValidationErrors('tenants.0.id');
    $this->patchJson("/api/admin/users/{$admin->id}", ['active' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('active');

    expect($this->owner->fresh()->name)->toBe($this->owner->name);

    Sanctum::actingAs($this->owner);
    $this->patchJson("/api/admin/users/{$this->member->id}", ['name' => 'X'])->assertForbidden();
});

it('closes the sessions of a deactivated account and blocks its sign-in', function () {
    $this->member->createToken('web');
    $admin = User::factory()->superadmin()->create();
    Sanctum::actingAs($admin);

    $this->patchJson("/api/admin/users/{$this->member->id}", ['active' => false])->assertOk()->assertJsonPath('data.active', false);
    expect($this->member->tokens()->count())->toBe(0);

    // The company can't undo what the platform decided.
    actingInTenant($this->owner, $this->tenant)->patchJson("/api/users/{$this->member->id}", ['active' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('active');

    $login = ['email' => $this->member->email, 'password' => 'password'];
    $this->postJson('/api/auth/login', $login)->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'Esta cuenta está desactivada. Habla con el administrador.']);

    Sanctum::actingAs($admin);
    $this->patchJson("/api/admin/users/{$this->member->id}", ['active' => true])->assertOk();
    $this->postJson('/api/auth/login', $login)->assertOk()->assertJsonStructure(['token']);
});
