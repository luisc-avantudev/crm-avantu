<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Identity\Actions\AddUserToTenant;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

/**
 * Creates a tenant with its default roles and its first owner.
 */
final readonly class CreateTenant
{
    public function __construct(
        private TenantContext $context,
        private AddUserToTenant $addUser,
    ) {}

    /**
     * @param  array{slug: string, name: string, plan: string, status?: string, currency?: string, timezone?: string, locale?: string, limits?: array<string, int|null>|null, features?: array<string, bool>|null}  $attributes
     */
    public function handle(array $attributes, User $owner): Tenant
    {
        return DB::transaction(function () use ($attributes, $owner) {
            $tenant = Tenant::query()->create($attributes);

            Permissions::sync();

            $this->context->run($tenant, function (Tenant $tenant) use ($owner) {
                foreach (Permissions::defaultRoles() as $name => $permissions) {
                    Role::findOrCreate($name, Permissions::GUARD)->syncPermissions(
                        Permission::query()->whereIn('name', $permissions)->where('guard_name', Permissions::GUARD)->get()
                    );
                }

                $this->addUser->handle($tenant, $owner, Permissions::ROLE_OWNER);

                activity('tenancy')
                    ->performedOn($tenant)
                    ->event('created')
                    ->log('Empresa creada');
            });

            activity('platform')
                ->performedOn($tenant)
                ->event('tenant_created')
                ->withProperties(['slug' => $tenant->slug, 'plan' => $tenant->plan, 'owner' => $owner->email])
                ->log('Empresa creada');

            return $tenant;
        });
    }
}
