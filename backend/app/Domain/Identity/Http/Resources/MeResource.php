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
            // A company that turned the user's access off or does not allow their email domain is not offered.
            'tenants' => $this->tenants()
                ->when(! $this->is_superadmin, fn ($query) => $query->whereNull('tenant_user.deactivated_at'))
                ->orderBy('name')->get(['tenants.slug', 'tenants.name', 'tenants.allowed_email_domains'])
                ->filter(fn (Tenant $tenant) => $this->is_superadmin || $tenant->allowsEmail($this->email))
                ->map(fn (Tenant $tenant) => ['slug' => $tenant->slug, 'name' => $tenant->name])
                ->values()
                ->all(),
        ];
    }
}
