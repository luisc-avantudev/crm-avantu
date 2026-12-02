<?php

namespace App\Domain\Admin\Http\Resources;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Plans;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Tenant
 */
class AdminTenantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'plan' => $this->plan,
            'status' => $this->status,
            'currency' => $this->currency,
            'timezone' => $this->timezone,
            'locale' => $this->locale,
            'limits' => $this->limits,
            'features' => $this->features,
            /**
             * Modules on, after applying plan and overrides.
             *
             * @var array<string, bool>
             */
            'modules' => collect(app(Plans::class)->modules())->mapWithKeys(fn (string $m) => [$m => $this->hasModule($m)])->all(),
            'users_count' => $this->whenCounted('users'),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
