<?php

namespace Database\Seeders;

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Actions\CreateTenant;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Local development data:
 *
 *   superadmin  admin@crm.local / password   -> http://admin.localhost:3000
 *   tenant demo owner@demo.local / password  -> http://demo.localhost:3000
 */
class DatabaseSeeder extends Seeder
{
    public function run(CreateTenant $createTenant): void
    {
        Permissions::sync();

        User::query()->firstOrCreate(['email' => 'admin@crm.local'], [
            'name' => 'Superadmin',
            'password' => 'password',
        ])->forceFill(['is_superadmin' => true])->save();

        if (Tenant::query()->where('slug', 'demo')->doesntExist()) {
            $owner = User::query()->firstOrCreate(['email' => 'owner@demo.local'], [
                'name' => 'Propietario Demo',
                'password' => 'password',
            ]);

            $createTenant->handle([
                'slug' => 'demo',
                'name' => 'Empresa Demo',
                'plan' => 'growth',
                'currency' => 'COP',
                'timezone' => 'America/Bogota',
                'locale' => 'es-CO',
            ], $owner);
        }
    }
}
