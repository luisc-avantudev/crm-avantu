<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class OrderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'source' => $this->source, 'external_id' => $this->external_id, 'account_id' => $this->account_id, 'account_name' => $this->account?->name, 'channel' => $this->channel, 'store' => $this->store, 'status' => $this->status, 'currency' => $this->currency, 'occurred_at' => $this->occurred_at, 'subtotal' => $this->subtotal, 'discount_total' => $this->discount_total, 'total' => $this->total, 'margin' => $this->margin, 'promotion' => $this->promotion, 'items' => OrderItemResource::collection($this->whenLoaded('items'))];
    }
}
