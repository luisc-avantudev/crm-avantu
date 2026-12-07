<?php

use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->admin = User::factory()->superadmin()->create(['name' => 'Ana Admin']);
});

it('is only for superadmins', function () {
    $tenant = createTenant();
    Sanctum::actingAs(ownerOf($tenant));

    $this->getJson('/api/admin/users')->assertForbidden();
});

it('lists every user with the tenants it belongs to', function () {
    $alfa = createTenant(['name' => 'Alfa']);
    $beta = createTenant(['name' => 'Beta']);
    $shared = memberOf($alfa);
    $beta->users()->attach($shared);
    Sanctum::actingAs($this->admin);

    $response = $this->getJson('/api/admin/users?per_page=100')->assertOk();

    expect($response->json('meta.total'))->toBe(4);
    $row = collect($response->json('data'))->firstWhere('id', $shared->id);
    expect(array_column($row['tenants'], 'name'))->toBe(['Alfa', 'Beta'])
        ->and($row['two_factor_enabled'])->toBeFalse()
        ->and($row)->not->toHaveKey('two_factor_secret');
});

it('filters by search, tenant and superadmin', function () {
    $alfa = createTenant(['name' => 'Alfa']);
    createTenant(['name' => 'Beta']);
    $member = memberOf($alfa);
    $member->forceFill(['name' => 'Zoe Vendedora', 'email' => 'zoe@alfa.test'])->save();
    Sanctum::actingAs($this->admin);

    $this->getJson('/api/admin/users?search=zoe@')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $member->id);
    $this->getJson("/api/admin/users?tenant={$alfa->id}")->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/admin/users?superadmin=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_superadmin', true);
});
