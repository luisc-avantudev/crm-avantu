<?php

namespace App\Domain\Accounts\Http\Resources;

use App\Domain\Accounts\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Contact */
class ContactResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'account_id' => $this->account_id,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'job_title' => $this->job_title,
            'is_primary' => $this->is_primary,
            'communication_preferences' => ContactPreferenceResource::collection($this->whenLoaded('communicationPreferences')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
