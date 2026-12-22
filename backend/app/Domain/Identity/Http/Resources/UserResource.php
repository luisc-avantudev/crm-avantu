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
            /** False when the person's access to this company is off. */
            'active' => $this->isActive() && $this->getRelationValue('pivot')?->getAttribute('deactivated_at') === null,
            /** The account is also used outside this company: only the person or the platform administrator can change its name, email and password. */
            'shared_account' => $this->isSharedAccount(),
            'two_factor_enabled' => $this->hasTwoFactorEnabled(),
            /** @var list<string> */
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->pluck('name')->values()->all()),
        ];
    }
}
