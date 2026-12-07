<?php

namespace App\Domain\Sales\Http\Resources;

use App\Domain\Sales\Models\Quote;
use App\Domain\Sales\Models\QuoteItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Quote */
class QuoteResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->effectiveStatus(),
            'account' => $this->account === null ? null : ['id' => $this->account->id, 'name' => $this->account->name, 'document_number' => $this->account->document_number],
            'contact' => $this->contact === null ? null : ['id' => $this->contact->id, 'name' => trim($this->contact->first_name.' '.($this->contact->last_name ?? '')), 'email' => $this->contact->email],
            'opportunity' => $this->opportunity === null ? null : ['id' => $this->opportunity->id, 'name' => $this->opportunity->name],
            'price_list_id' => $this->price_list_id,
            'currency' => $this->currency,
            'issued_on' => $this->issued_on->toDateString(),
            'valid_until' => $this->valid_until?->toDateString(),
            'notes' => $this->notes,
            'terms' => $this->terms,
            'subtotal' => (float) $this->subtotal,
            'discount_total' => (float) $this->discount_total,
            'tax_total' => (float) $this->tax_total,
            'total' => (float) $this->total,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'sent_to' => $this->sent_to,
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'order_id' => $this->order_id,
            'erp_reference' => $this->erp_reference,
            'created_by' => $this->creator === null ? null : ['id' => $this->creator->id, 'name' => $this->creator->name],
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (QuoteItem $item) => [
                'id' => $item->id, 'product_id' => $item->product_id, 'sku' => $item->sku, 'description' => $item->description,
                'quantity' => (float) $item->quantity, 'list_price' => (float) $item->list_price, 'unit_price' => (float) $item->unit_price,
                'discount_percent' => (float) $item->discount_percent, 'tax_percent' => (float) $item->tax_percent,
                'subtotal' => (float) $item->subtotal, 'discount' => (float) $item->discount, 'tax' => (float) $item->tax, 'total' => (float) $item->total,
            ])->values()),
        ];
    }
}
