<?php

namespace App\Domain\Integrations\Http\Resources;

use App\Domain\Integrations\Models\StockReservation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StockReservation */
class StockReservationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'account_id' => $this->account_id,
            'product' => $this->whenLoaded('product', fn () => ['id' => $this->product?->id, 'name' => $this->product?->name]),
            'quantity' => (float) $this->quantity, 'store' => $this->store, 'external_reference' => $this->external_reference, 'status' => $this->status,
            'expires_at' => $this->expires_at?->toIso8601String(), 'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
