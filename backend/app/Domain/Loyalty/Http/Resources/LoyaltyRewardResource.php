<?php

namespace App\Domain\Loyalty\Http\Resources;

use App\Domain\Loyalty\Models\LoyaltyReward;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LoyaltyReward */
class LoyaltyRewardResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'points' => $this->points,
            'value' => $this->value,
            'product_code' => $this->product_code,
            'is_active' => $this->is_active,
        ];
    }
}
