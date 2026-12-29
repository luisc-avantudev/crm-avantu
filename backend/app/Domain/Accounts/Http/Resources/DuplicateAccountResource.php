<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\Account;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** @mixin Account */
class DuplicateAccountResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $last = $this->resource->getAttribute('orders_max_occurred_at');

        return [
            'id' => $this->id,
            'type' => $this->type,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'document_type' => $this->document_type,
            'document_number' => $this->document_number,
            'orders_count' => (int) $this->resource->getAttribute('orders_count'),
            'last_order_at' => $last === null ? null : Carbon::parse($last)->toIso8601String(),
            'created_at' => $this->created_at,
        ];
    }
}
