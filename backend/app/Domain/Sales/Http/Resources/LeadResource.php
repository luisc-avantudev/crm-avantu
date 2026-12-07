<?php

namespace App\Domain\Sales\Http\Resources;

use App\Domain\Sales\Models\Lead;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Lead */
class LeadResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source' => $this->source,
            'source_detail' => $this->source_detail,
            'external_id' => $this->external_id,
            'status' => $this->status,
            'name' => $this->name,
            'company' => $this->company,
            'job_title' => $this->job_title,
            'email' => $this->email,
            'phone' => $this->phone,
            'document_type' => $this->document_type,
            'document_number' => $this->document_number,
            'estimated_value' => $this->estimated_value === null ? null : (float) $this->estimated_value,
            'notes' => $this->notes,
            'owner' => $this->owner === null ? null : ['id' => $this->owner->id, 'name' => $this->owner->name],
            'disqualified_reason' => $this->disqualified_reason,
            'account' => $this->account === null ? null : ['id' => $this->account->id, 'name' => $this->account->name],
            'opportunity_id' => $this->opportunity_id,
            'converted_at' => $this->converted_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
