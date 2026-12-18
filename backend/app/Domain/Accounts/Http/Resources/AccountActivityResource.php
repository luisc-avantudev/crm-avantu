<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\AccountActivity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AccountActivity */
class AccountActivityResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'account_name' => $this->whenLoaded('account', fn () => $this->account?->name),
            'priority' => $this->account_priority === null ? null : (float) $this->account_priority,
            'actor' => $this->whenLoaded('actor', fn () => $this->actor?->name),
            'assigned_to' => $this->assigned_to,
            'assignee' => $this->whenLoaded('assignee', fn () => $this->assignee?->name),
            'product_id' => $this->product_id,
            'product_name' => $this->whenLoaded('product', fn () => $this->product?->name),
            'segment_id' => $this->segment_id,
            'segment_name' => $this->whenLoaded('segment', fn () => $this->segment?->name),
            'queue' => $this->queue,
            'channel' => $this->channel,
            'outcome' => $this->outcome,
            'outcome_note' => $this->outcome_note,
            'type' => $this->type,
            'title' => $this->title,
            'description' => $this->description,
            'occurred_at' => $this->occurred_at,
            'due_at' => $this->due_at,
            'completed_at' => $this->completed_at,
            'created_at' => $this->created_at,
            'campaign_id' => $this->campaignId(),
        ];
    }

    /** The campaign a campaign activity comes from (source_key campaign:{id}:{recipient}), so the timeline can link to it. */
    private function campaignId(): ?int
    {
        if ($this->type !== 'campaign' || $this->source_key === null || preg_match('/^campaign:(\d+):/', $this->source_key, $match) !== 1) {
            return null;
        }

        return (int) $match[1];
    }
}
