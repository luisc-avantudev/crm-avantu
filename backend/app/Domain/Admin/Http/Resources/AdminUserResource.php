<?php

namespace App\Domain\Admin\Http\Resources;

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A user as the superadmin sees it: across every tenant it belongs to.
 *
 * @mixin User
 */
class AdminUserResource extends JsonResource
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
            /** False when the platform administrator turned the account off. */
            'active' => $this->isActive(),
            'is_superadmin' => $this->is_superadmin,
            'two_factor_enabled' => $this->hasTwoFactorEnabled(),
            /** @var list<array{id: int, slug: string, name: string, status: string, role: string|null, active: bool}> */
            'tenants' => $this->tenants->map(fn (Tenant $tenant) => [
                'id' => $tenant->id,
                'slug' => $tenant->slug,
                'name' => $tenant->name,
                'status' => $tenant->status,
                'role' => $tenant->getAttribute('member_role'),
                'active' => $tenant->getRelationValue('pivot')?->getAttribute('deactivated_at') === null,
            ])->values()->all(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
