<?php

namespace App\Domain\Accounts\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'source' => $this->source, 'external_id' => $this->external_id, 'sku' => $this->sku, 'name' => $this->name, 'category' => $this->category, 'brand' => $this->brand, 'presentation' => $this->presentation, 'recurrence_type' => $this->recurrence_type, 'cycle_days' => $this->cycle_days, 'reminder_days' => $this->reminder_days, 'substitute_group' => $this->substitute_group, 'is_active' => $this->is_active, 'attributes' => $this->attributes ?? []];
    }
}
