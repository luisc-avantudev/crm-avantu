<?php

use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->admin = User::factory()->superadmin()->create();
});

it('is only for superadmins', function () {
    $tenant = createTenant();
    Sanctum::actingAs(ownerOf($tenant));

    $this->getJson('/api/admin/tenants')->assertForbidden();
    $this->postJson('/api/admin/tenants', [])->assertForbidden();
});

it('creates a tenant with its default roles and owner', function () {
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/admin/tenants', [
        'slug' => 'Holanda-Pets',
        'name' => 'Holanda Pets',
        'plan' => 'growth',
        'currency' => 'COP',
        'timezone' => 'America/Bogota',
        'locale' => 'es-CO',
        'owner_email' => 'duena@holanda.test',
        'owner_name' => 'Dueña',
        'owner_password' => 'una-clave-segura-123',
    ])->assertCreated()
        ->assertJsonPath('data.slug', 'holanda-pets')
        ->assertJsonPath('data.modules.b2c', true)
        ->assertJsonPath('data.users_count', 1);

    $tenant = Tenant::query()->where('slug', 'holanda-pets')->firstOrFail();
    $owner = User::query()->where('email', 'duena@holanda.test')->firstOrFail();

    asTenant($tenant, function () use ($owner) {
        expect(Role::query()->pluck('name')->sort()->values()->all())->toBe(['admin', 'member', 'owner'])
            ->and($owner->hasRole(Permissions::ROLE_OWNER))->toBeTrue()
            ->and($owner->can(Permissions::SETTINGS_MANAGE))->toBeTrue();
    });
});

it('rejects reserved and duplicated slugs', function (string $slug) {
    createTenant(['slug' => 'taken']);
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/admin/tenants', ['slug' => $slug, 'name' => 'X', 'plan' => 'starter', 'owner_email' => $this->admin->email])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('slug');
})->with(['admin', 'api', 'taken', 'no spaces', '-dash']);

it('changes plan, status, limits and modules', function () {
    $tenant = createTenant(['plan' => 'starter']);
    Sanctum::actingAs($this->admin);

    $this->patchJson("/api/admin/tenants/{$tenant->id}", [
        'plan' => 'enterprise',
        'status' => 'suspended',
        'limits' => ['users' => 50],
        'features' => ['b2b' => false],
    ])->assertOk()
        ->assertJsonPath('data.status', 'suspended')
        ->assertJsonPath('data.modules.b2c', true)
        ->assertJsonPath('data.modules.b2b', false);

    expect($tenant->fresh()?->limit('users'))->toBe(50);

    // Per-company modules: on outside the plan, and null goes back to the plan.
    $this->patchJson("/api/admin/tenants/{$tenant->id}", ['features' => ['mascotas' => true, 'b2b' => null]])->assertOk()
        ->assertJsonPath('data.features', ['mascotas' => true])
        ->assertJsonPath('data.modules.mascotas', true)
        ->assertJsonPath('data.modules.b2b', true);
});

it('lists tenants with their user count', function () {
    createTenant(['name' => 'Alfa']);
    createTenant(['name' => 'Beta']);
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/admin/tenants?search=alf')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.users_count', 1);
});
