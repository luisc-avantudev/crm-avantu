<?php

namespace App\Domain\Tenancy\Http\Resources;

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Plans;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Pennant\Feature;

/**
 * Everything the front needs to draw the tenant's shell: regional settings,
 * active modules and what the signed-in user may do.
 *
 * @mixin Tenant
 */
class CurrentTenantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();
        $modules = app(Plans::class)->modules();

        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'plan' => $this->plan,
            'status' => $this->status,
            /** ISO 4217, e.g. COP */
            'currency' => $this->currency,
            /** IANA time zone, e.g. America/Bogota */
            'timezone' => $this->timezone,
            /** BCP 47, e.g. es-CO */
            'locale' => $this->locale,
            /** @var array<string, bool> */
            'features' => collect($modules)->mapWithKeys(fn (string $module) => [$module => Feature::active($module)])->all(),
            /** @var list<string> */
            'permissions' => $user->is_superadmin
                ? Permissions::all()
                : $user->getAllPermissions()->pluck('name')->values()->all(),
            /** @var list<string> */
            'roles' => $user->getRoleNames()->values()->all(),
            'support_access' => ! $user->belongsToTenant($this->resource),
        ];
    }
}
