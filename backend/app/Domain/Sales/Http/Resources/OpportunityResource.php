<?php

namespace App\Domain\Sales\Http\Resources;

use App\Domain\Sales\Models\Opportunity;
use App\Domain\Sales\Models\Quote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Opportunity */
class OpportunityResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $probability = $this->stage->probability ?? 0;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'account' => $this->account === null ? null : ['id' => $this->account->id, 'name' => $this->account->name, 'type' => $this->account->type],
            'contact' => $this->contact === null ? null : ['id' => $this->contact->id, 'name' => trim($this->contact->first_name.' '.($this->contact->last_name ?? '')), 'email' => $this->contact->email],
            'pipeline_id' => $this->pipeline_id,
            'stage_id' => $this->stage_id,
            'stage' => $this->stage === null ? null : ['id' => $this->stage->id, 'name' => $this->stage->name, 'kind' => $this->stage->kind, 'probability' => $probability],
            'owner' => $this->owner === null ? null : ['id' => $this->owner->id, 'name' => $this->owner->name],
            'amount' => (float) $this->amount,
            'weighted_amount' => round((float) $this->amount * $probability / 100, 2),
            'currency' => $this->currency,
            'expected_close_date' => $this->expected_close_date?->toDateString(),
            'status' => $this->status,
            'lost_reason' => $this->lost_reason,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'stage_changed_at' => $this->stage_changed_at?->toIso8601String(),
            'source' => $this->source,
            'lead_id' => $this->lead_id,
            'notes' => $this->notes,
            'position' => $this->position,
            'created_at' => $this->created_at?->toIso8601String(),
            'quotes' => $this->whenLoaded('quotes', fn () => $this->quotes->map(fn (Quote $quote) => [
                'id' => $quote->id, 'number' => $quote->number, 'status' => $quote->effectiveStatus(), 'total' => (float) $quote->total, 'issued_on' => $quote->issued_on->toDateString(),
            ])->values()),
        ];
    }
}
