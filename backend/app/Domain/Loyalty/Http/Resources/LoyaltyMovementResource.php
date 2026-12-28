<?php

namespace App\Domain\Loyalty\Http\Resources;

use App\Domain\Loyalty\Models\LoyaltyMovement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LoyaltyMovement */
class LoyaltyMovementResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'account_name' => $this->whenLoaded('account', fn () => $this->account?->name),
            'type' => $this->type,
            'points' => $this->points,
            'source' => $this->source,
            'invoice_number' => $this->invoice_number,
            'purchase_amount' => $this->purchase_amount,
            'reward_name' => $this->reward_name,
            'actor' => $this->whenLoaded('actor', fn () => $this->actor?->name),
            'note' => $this->note,
            'occurred_at' => $this->occurred_at,
        ];
    }
}
