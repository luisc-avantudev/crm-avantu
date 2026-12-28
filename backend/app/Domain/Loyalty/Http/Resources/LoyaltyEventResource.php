<?php

namespace App\Domain\Loyalty\Http\Resources;

use App\Domain\Loyalty\Models\LoyaltyEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LoyaltyEvent */
class LoyaltyEventResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_number' => $this->invoice_number,
            'status' => $this->status,
            'detail' => $this->detail,
            'can_retry' => $this->canRetry(),
            'payload' => $this->payload,
            'received_at' => $this->created_at,
            'movements' => LoyaltyMovementResource::collection($this->whenLoaded('movements')),
        ];
    }
}
