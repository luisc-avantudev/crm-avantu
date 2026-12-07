<?php

use App\Domain\Audit\Models\Activity;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permissions;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->a = createTenant(['slug' => 'tenant-a', 'name' => 'Empresa A', 'currency' => 'COP', 'locale' => 'es-CO']);
    $this->b = createTenant(['slug' => 'tenant-b', 'name' => 'Empresa B', 'currency' => 'USD', 'locale' => 'en-US', 'timezone' => 'America/New_York']);
    $this->ownerA = ownerOf($this->a);
    $this->ownerB = ownerOf($this->b);
});

describe('resolving the tenant', function () {
    it('returns the tenant, its regional settings, modules and the user permissions', function () {
        actingInTenant($this->ownerA, $this->a)->getJson('/api/tenant')
            ->assertOk()
            ->assertJsonPath('data.slug', 'tenant-a')
            ->assertJsonPath('data.currency', 'COP')
            ->assertJsonPath('data.timezone', 'America/Bogota')
            ->assertJsonPath('data.locale', 'es-CO')
            ->assertJsonPath('data.features.b2c', false)
            ->assertJsonPath('data.roles', [Permissions::ROLE_OWNER])
            ->assertJsonPath('data.support_access', false)
            ->assertJsonPath('data.permissions', Permissions::all());
    });

    it('requires the X-Tenant header', function () {
        Sanctum::actingAs($this->ownerA);

        $this->getJson('/api/tenant')->assertStatus(400);
    });

    it('returns 404 for an unknown tenant', function () {
        Sanctum::actingAs($this->ownerA);

        $this->withHeader('X-Tenant', 'nope')->getJson('/api/tenant')->assertNotFound();
    });

    it('requires authentication', function () {
        $this->withHeader('X-Tenant', 'tenant-a')->getJson('/api/tenant')->assertUnauthorized();
    });

    it('rejects a user who does not belong to the tenant', function () {
        actingInTenant($this->ownerA, $this->b)->getJson('/api/tenant')->assertForbidden();
        actingInTenant($this->ownerA, $this->b)->getJson('/api/users')->assertForbidden();
        actingInTenant($this->ownerA, $this->b)->getJson('/api/audit-log')->assertForbidden();
    });

    it('blocks a suspended tenant, except its own status and subscription', function () {
        $this->a->update(['status' => 'suspended']);

        actingInTenant($this->ownerA, $this->a)->getJson('/api/users')->assertForbidden();
        actingInTenant($this->ownerA, $this->a)->patchJson('/api/tenant', ['name' => 'X'])->assertForbidden();
        actingInTenant($this->ownerA, $this->a)->getJson('/api/tenant')->assertOk()->assertJsonPath('data.status', 'suspended');
        actingInTenant($this->ownerA, $this->a)->getJson('/api/billing')->assertOk();
        actingInTenant($this->ownerA, $this->b)->getJson('/api/billing')->assertForbidden();
    });
});

describe('cross-tenant access through the API', function () {
    it('lists only the users of the current tenant', function () {
        $emails = actingInTenant($this->ownerA, $this->a)->getJson('/api/users')
            ->assertOk()
            ->json('data.*.email');

        expect($emails)->toBe([$this->ownerA->email]);
    });

    it('cannot change or remove a user of another tenant', function () {
        $memberB = memberOf($this->b);

        actingInTenant($this->ownerA, $this->a)->patchJson("/api/users/{$memberB->id}", ['role' => 'admin'])->assertNotFound();
        actingInTenant($this->ownerA, $this->a)->deleteJson("/api/users/{$memberB->id}")->assertNotFound();

        expect(asTenant($this->b, fn () => $memberB->fresh()?->hasRole(Permissions::ROLE_MEMBER)))->toBeTrue()
            ->and($memberB->belongsToTenant($this->b))->toBeTrue();
    });

    it('cannot assign a role that only exists in another tenant', function () {
        asTenant($this->b, fn () => Role::create(['name' => 'only-in-b', 'guard_name' => 'web']));

        actingInTenant($this->ownerA, $this->a)->postJson('/api/users', [
            'email' => 'new@a.test', 'name' => 'Nueva', 'password' => 'una-clave-segura-123', 'role' => 'only-in-b',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
    });

    it('only shows the current tenant\'s roles and audit log', function () {
        actingInTenant($this->ownerA, $this->a)->getJson('/api/roles')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $logs = actingInTenant($this->ownerA, $this->a)->getJson('/api/audit-log')->assertOk()->json('data');
        $ids = collect($logs)->pluck('id');
        $idsOfB = asTenant($this->b, fn () => Activity::query()->pluck('id'));

        expect($ids)->not->toBeEmpty()
            ->and($ids->intersect($idsOfB))->toBeEmpty();
    });

    it('does not carry permissions from one tenant to another', function () {
        $user = memberOf($this->a, Permissions::ROLE_OWNER);
        asTenant($this->b, function () use ($user) {
            $this->b->users()->attach($user);
            $user->assignRole(Permissions::ROLE_MEMBER);
        });

        actingInTenant($user, $this->a)->getJson('/api/audit-log')->assertOk();
        actingInTenant($user, $this->b)->getJson('/api/audit-log')->assertForbidden();
        actingInTenant($user, $this->b)->getJson('/api/tenant')->assertJsonPath('data.permissions', [Permissions::USERS_VIEW, Permissions::ACCOUNTS_VIEW]);
    });
});

describe('superadmin support access', function () {
    it('lets a superadmin enter any tenant and records it in that tenant\'s audit log', function () {
        $admin = User::factory()->superadmin()->create();

        actingInTenant($admin, $this->a)->getJson('/api/tenant')
            ->assertOk()
            ->assertJsonPath('data.support_access', true);

        $entry = asTenant($this->a, fn () => Activity::query()->where('event', 'support_access')->first());

        expect($entry)->not->toBeNull()
            ->and($entry?->causer_id)->toBe($admin->id)
            ->and(asTenant($this->b, fn () => Activity::query()->where('event', 'support_access')->exists()))->toBeFalse();
    });
});

describe('rate limiting per tenant', function () {
    it('applies each tenant\'s own request budget', function () {
        $this->a->update(['limits' => ['api_requests_per_minute' => 2]]);

        actingInTenant($this->ownerA, $this->a)->getJson('/api/tenant')->assertOk();
        actingInTenant($this->ownerA, $this->a)->getJson('/api/tenant')->assertOk();
        actingInTenant($this->ownerA, $this->a)->getJson('/api/tenant')->assertTooManyRequests();

        actingInTenant($this->ownerB, $this->b)->getJson('/api/tenant')->assertOk();
    });
});
