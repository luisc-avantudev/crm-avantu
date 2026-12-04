<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\ContactCommunicationPreference;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ContactCommunicationPreference */
class ContactPreferenceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'account_id' => $this->account_id, 'contact_id' => $this->contact_id, 'channel' => $this->channel, 'is_allowed' => $this->is_allowed, 'consent_status' => $this->consent_status, 'consented_at' => $this->consented_at, 'consent_source' => $this->consent_source, 'legal_basis' => $this->legal_basis, 'preferences' => $this->preferences ?? []];
    }
}
