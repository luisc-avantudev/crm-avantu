<?php

namespace App\Domain\Identity\Http\Resources;

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in user and the tenants they can open.
 *
 * @mixin User
 */
class MeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'is_superadmin' => $this->is_superadmin,
            'two_factor_enabled' => $this->hasTwoFactorEnabled(),
            'tenants' => $this->tenants()->orderBy('name')->get(['tenants.slug', 'tenants.name'])
                ->map(fn (Tenant $tenant) => ['slug' => $tenant->slug, 'name' => $tenant->name])
                ->values()
                ->all(),
        ];
    }
}
