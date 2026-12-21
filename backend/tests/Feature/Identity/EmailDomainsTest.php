<?php

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->admin = User::factory()->superadmin()->create();
    $this->tenant = createTenant(['slug' => 'holanda', 'plan' => 'growth'], User::factory()->create(['email' => 'duena@laholandapets.com']));
    $this->owner = ownerOf($this->tenant);
});

it('matches email domains exactly and case-insensitively', function () {
    $tenant = new Tenant(['allowed_email_domains' => ['laholandapets.com']]);

    expect($tenant->allowsEmail('ana@laholandapets.com'))->toBeTrue()
        ->and($tenant->allowsEmail('Ana@LaHolandaPets.COM'))->toBeTrue()
        ->and($tenant->allowsEmail('ana@gmail.com'))->toBeFalse()
        ->and($tenant->allowsEmail('ana@sub.laholandapets.com'))->toBeFalse()
        ->and($tenant->allowsEmail('ana@laholandapets.com.co'))->toBeFalse()
        ->and((new Tenant)->allowsEmail('ana@gmail.com'))->toBeTrue()
        ->and(Tenant::normalizeEmailDomains([' @LaHolandaPets.com ', 'laholandapets.com', '']))->toBe(['laholandapets.com'])
        ->and(Tenant::normalizeEmailDomains(['', ' ']))->toBeNull();
});

it('lets the platform administrator set the domains, and normalizes them', function () {
    Sanctum::actingAs($this->admin);

    $this->patchJson("/api/admin/tenants/{$this->tenant->id}", ['allowed_email_domains' => ['@LaHolandaPets.com', 'laholandapets.com']])
        ->assertOk()
        ->assertJsonPath('data.allowed_email_domains', ['laholandapets.com'])
        ->assertJsonPath('data.users_outside_email_domains', []);

    $this->patchJson("/api/admin/tenants/{$this->tenant->id}", ['allowed_email_domains' => ['no es un dominio']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('allowed_email_domains.0');

    $this->patchJson("/api/admin/tenants/{$this->tenant->id}", ['allowed_email_domains' => []])
        ->assertOk()
        ->assertJsonPath('data.allowed_email_domains', null);
});

it('does not let the company change its own domains', function () {
    $this->tenant->update(['allowed_email_domains' => ['laholandapets.com']]);
    actingInTenant($this->owner, $this->tenant)->patchJson('/api/tenant', ['name' => 'Holanda', 'allowed_email_domains' => null]);

    expect($this->tenant->fresh()?->allowed_email_domains)->toBe(['laholandapets.com']);
    Sanctum::actingAs($this->owner);
    $this->patchJson("/api/admin/tenants/{$this->tenant->id}", ['allowed_email_domains' => null])->assertForbidden();
});

it('only adds users with an allowed email', function () {
    $this->tenant->update(['allowed_email_domains' => ['laholandapets.com']]);

    actingInTenant($this->owner, $this->tenant)->postJson('/api/users', [
        'email' => 'ana@gmail.com', 'name' => 'Ana', 'password' => 'una-clave-segura-123', 'role' => Permissions::ROLE_MEMBER,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'Esta empresa solo permite usuarios con correo @laholandapets.com.']);

    expect(User::query()->where('email', 'ana@gmail.com')->exists())->toBeFalse();

    actingInTenant($this->owner, $this->tenant)->postJson('/api/users', [
        'email' => 'Ana@LaHolandaPets.com', 'name' => 'Ana', 'password' => 'una-clave-segura-123', 'role' => Permissions::ROLE_MEMBER,
    ])->assertCreated()->assertJsonPath('data.email', 'ana@laholandapets.com');
});

it('closes the company to members with another domain, but not to support', function () {
    $outsider = memberOf($this->tenant);
    Sanctum::actingAs($this->admin);
    $this->patchJson("/api/admin/tenants/{$this->tenant->id}", ['allowed_email_domains' => ['laholandapets.com']])
        ->assertOk()
        ->assertJsonPath('data.users_outside_email_domains', [$outsider->email]);

    actingInTenant($outsider, $this->tenant)->getJson('/api/tenant')
        ->assertForbidden()
        ->assertJsonPath('message', 'Esta empresa solo permite el acceso con correo @laholandapets.com.');
    Sanctum::actingAs($outsider);
    expect($this->getJson('/api/me')->assertOk()->json('data.tenants'))->toBe([]);

    actingInTenant($this->owner, $this->tenant)->getJson('/api/tenant')->assertOk()->assertJsonPath('data.allowed_email_domains', ['laholandapets.com']);
    actingInTenant($this->admin, $this->tenant)->getJson('/api/tenant')->assertOk();
});

it('creates a company only with an owner of an allowed domain', function () {
    Sanctum::actingAs($this->admin);
    $payload = [
        'slug' => 'otra', 'name' => 'Otra', 'plan' => 'starter', 'allowed_email_domains' => ['otra.com'],
        'owner_name' => 'Dueña', 'owner_password' => 'una-clave-segura-123',
    ];

    $this->postJson('/api/admin/tenants', $payload + ['owner_email' => 'duena@gmail.com'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('owner_email');

    $this->postJson('/api/admin/tenants', $payload + ['owner_email' => 'duena@otra.com'])
        ->assertCreated()
        ->assertJsonPath('data.allowed_email_domains', ['otra.com']);
});
