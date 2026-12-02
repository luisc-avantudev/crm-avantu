<?php

namespace Database\Factories;

use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Creates a bare tenant row. To get default roles and an owner use
 * App\Domain\Tenancy\Actions\CreateTenant (or Tests\Support\Tenancy).
 *
 * @extends Factory<Tenant>
 */
class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'slug' => Str::slug(Str::limit($name, 40, '')).'-'.Str::lower(Str::random(4)),
            'name' => $name,
            'plan' => 'starter',
            'status' => TenantStatus::Active,
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'locale' => 'es-CO',
        ];
    }

    public function suspended(): static
    {
        return $this->state(fn () => ['status' => TenantStatus::Suspended]);
    }
}
