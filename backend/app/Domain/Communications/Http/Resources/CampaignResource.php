<?php

namespace App\Domain\Communications\Http\Resources;

use App\Domain\Communications\Models\Campaign;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Campaign */
class CampaignResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'bridge_campaign_id' => $this->bridge_campaign_id,
            'channel' => $this->channel,
            'name' => $this->name,
            'status' => $this->status,
            'editable' => $this->editable(),
            'phone_number_id' => $this->phone_number_id,
            'template_id' => $this->template_id,
            'template_name' => $this->template_name,
            'smtp_profile_id' => $this->smtp_profile_id,
            'email_provider_profile_id' => $this->email_provider_profile_id,
            'email_audience_id' => $this->email_audience_id,
            'email_audience_name' => $this->email_audience_name,
            'provider_error' => $this->provider_error,
            'subject' => $this->subject,
            'text' => $this->text,
            'text_format' => $this->text_format,
            // The HTML (with its images) is heavy: only when one campaign is shown.
            'html' => $this->when($request->route('campaign') !== null, fn () => $this->html),
            'form_id' => $this->form_id,
            'message_template_id' => $this->message_template_id,
            'audience' => $this->audience_filters,
            'holdout_percent' => $this->holdout_percent,
            'recipient_count' => $this->recipient_count,
            'holdout_count' => $this->holdout_count,
            'excluded_count' => $this->excluded_count,
            'sent_count' => $this->sent_count,
            'failed_count' => $this->failed_count,
            'estimated_cost' => $this->estimated_cost,
            'charged_cost' => $this->charged_cost,
            'currency' => $this->currency,
            'sms_budget' => $this->sms_budget,
            // Refused emails that can be sent again: confirmed back as they come.
            'email_retry' => $this->email_retry,
            'pause_reason' => $this->pause_reason,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'last_synced_at' => $this->last_synced_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
