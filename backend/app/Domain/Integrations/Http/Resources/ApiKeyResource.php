<?php

namespace App\Domain\Integrations\Http\Resources;

use App\Domain\Integrations\Models\ApiKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ApiKey */
class ApiKeyResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'prefix' => 'crm_'.$this->prefix.'_…', 'abilities' => $this->abilities,
            'last_used_at' => $this->last_used_at?->toIso8601String(), 'expires_at' => $this->expires_at?->toIso8601String(),
            'revoked_at' => $this->revoked_at?->toIso8601String(), 'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
