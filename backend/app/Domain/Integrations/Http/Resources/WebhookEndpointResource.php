<?php

namespace App\Domain\Integrations\Http\Resources;

use App\Domain\Integrations\Models\WebhookEndpoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WebhookEndpoint */
class WebhookEndpointResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'url' => $this->url, 'description' => $this->description, 'events' => $this->events,
            'is_active' => $this->is_active, 'consecutive_failures' => $this->consecutive_failures,
            'last_delivery_at' => $this->last_delivery_at?->toIso8601String(), 'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
