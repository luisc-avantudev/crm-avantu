<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\FieldDefinition;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin FieldDefinition */
class FieldDefinitionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'is_required' => $this->is_required,
            'is_active' => $this->is_active,
            'options' => $this->options ?? [],
            'position' => $this->position,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
