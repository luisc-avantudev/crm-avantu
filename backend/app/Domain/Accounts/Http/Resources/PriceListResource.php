<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\PriceList;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PriceList */
class PriceListResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'key' => $this->key, 'name' => $this->name, 'currency' => $this->currency, 'starts_at' => $this->starts_at, 'ends_at' => $this->ends_at, 'is_active' => $this->is_active, 'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => ['product_id' => $item->product_id, 'product_name' => $item->product?->name, 'sku' => $item->product?->sku, 'unit_price' => $item->unit_price]))];
    }
}
