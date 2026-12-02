<?php

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Actions\CreateTenant;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshDatabaseAsOwner;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test case
|--------------------------------------------------------------------------
|
| Feature tests run against PostgreSQL (database crm_test). Migrations run
| as crm_owner and the tests themselves as crm_app, like production.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabaseAsOwner::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Unit');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * A tenant with its default roles and an owner (CreateTenant action).
 *
 * @param  array<string, mixed>  $attributes
 */
function createTenant(array $attributes = [], ?User $owner = null): Tenant
{
    $attributes = Tenant::factory()->raw($attributes);
    $attributes['status'] = $attributes['status'] instanceof BackedEnum ? $attributes['status']->value : $attributes['status'];

    return app(CreateTenant::class)->handle($attributes, $owner ?? User::factory()->create());
}

/**
 * A user who belongs to the tenant with the given role.
 */
function memberOf(Tenant $tenant, string $role = Permissions::ROLE_MEMBER): User
{
    $user = User::factory()->create();

    app(TenantContext::class)->run($tenant, function () use ($tenant, $user, $role) {
        $tenant->users()->attach($user);
        $user->assignRole($role);
    });

    return $user;
}

function ownerOf(Tenant $tenant): User
{
    /** @var User */
    return app(TenantContext::class)->run($tenant, fn () => User::role(Permissions::ROLE_OWNER)
        ->whereHas('tenants', fn ($q) => $q->whereKey($tenant->id))
        ->firstOrFail());
}

/**
 * Authenticates (Sanctum) and sends X-Tenant on the following requests.
 */
function actingInTenant(User $user, Tenant $tenant): TestCase
{
    Sanctum::actingAs($user);

    /** @var TestCase $test */
    $test = test();

    return $test->withHeader('X-Tenant', $tenant->slug);
}

/**
 * @template T
 *
 * @param  callable(Tenant): T  $callback
 * @return T
 */
function asTenant(Tenant $tenant, callable $callback): mixed
{
    return app(TenantContext::class)->run($tenant, $callback);
}
