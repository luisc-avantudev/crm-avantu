<?php

namespace App\Domain\Integrations\Http\Resources;

use App\Domain\Integrations\Models\WebhookDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WebhookDelivery */
class WebhookDeliveryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id, 'uuid' => $this->uuid, 'event' => $this->event, 'status' => $this->status, 'attempts' => $this->attempts,
            'response_status' => $this->response_status, 'error' => $this->error, 'payload' => $this->payload,
            'delivered_at' => $this->delivered_at?->toIso8601String(), 'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
