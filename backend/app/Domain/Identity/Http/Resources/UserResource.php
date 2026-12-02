<?php

namespace App\Domain\Identity\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class UserResource extends JsonResource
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
            'two_factor_enabled' => $this->hasTwoFactorEnabled(),
            /** @var list<string> */
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->pluck('name')->values()->all()),
        ];
    }
}
