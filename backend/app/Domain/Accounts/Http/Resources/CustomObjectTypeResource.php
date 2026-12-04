<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\CustomObjectType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CustomObjectType */
class CustomObjectTypeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'label' => $this->label,
            'plural_label' => $this->plural_label,
            'is_catalog' => $this->is_catalog,
            'fields' => $this->fields ?? [],
            'records_count' => $this->whenCounted('records'),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
