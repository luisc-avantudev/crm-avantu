<?php

namespace App\Domain\Forms\Http\Resources;

use App\Domain\Forms\Models\DataForm;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DataForm */
class DataFormResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'variable' => '{{ '.$this->variable().' }}',
            'name' => $this->name,
            'title' => $this->title,
            'intro' => $this->intro,
            'thanks' => $this->thanks,
            'account_fields' => $this->account_fields ?? [],
            'object_type_id' => $this->object_type_id,
            'object_label' => $this->objectType?->plural_label,
            'object_fields' => $this->object_fields ?? [],
            'allow_multiple' => $this->allow_multiple,
            'verification' => $this->verification,
            'link_days' => $this->link_days,
            'is_active' => $this->is_active,
            'stats' => [
                'links' => (int) ($this->links_count ?? 0),
                'opened' => (int) ($this->opened_count ?? 0),
                'submitted' => (int) ($this->submitted_count ?? 0),
            ],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
