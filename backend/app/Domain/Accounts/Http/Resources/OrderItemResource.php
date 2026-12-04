<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OrderItem */
class OrderItemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'product_id' => $this->product_id, 'product_name' => $this->product_name, 'sku' => $this->sku, 'quantity' => $this->quantity, 'list_price' => $this->list_price, 'unit_price' => $this->unit_price, 'discount' => $this->discount, 'total' => $this->total, 'promotion' => $this->promotion, 'pet_record_id' => $this->pet_record_id];
    }
}
