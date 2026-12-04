<?php

namespace App\Domain\Integrations\Http\Resources;

use App\Domain\Integrations\Models\StockAlert;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StockAlert */
class StockAlertResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product' => $this->whenLoaded('product', fn () => ['id' => $this->product?->id, 'name' => $this->product?->name, 'sku' => $this->product?->sku, 'brand' => $this->product?->brand, 'presentation' => $this->product?->presentation, 'substitute_group' => $this->product?->substitute_group]),
            'store' => $this->store === '' ? null : $this->store,
            'quantity' => $this->quantity === null ? null : (float) $this->quantity,
            'demand_accounts' => $this->demand_accounts, 'demand_units' => (float) $this->demand_units, 'horizon_days' => $this->horizon_days,
            'opened_at' => $this->opened_at->toIso8601String(), 'resolved_at' => $this->resolved_at?->toIso8601String(), 'evaluated_at' => $this->evaluated_at->toIso8601String(),
        ];
    }
}
