<?php

namespace App\Domain\Integrations\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $webhook_endpoint_id
 * @property string $uuid
 * @property string $event
 * @property array<string, mixed> $payload
 * @property string $status pending | delivered | failed
 * @property int $attempts
 * @property int|null $response_status
 * @property string|null $error
 * @property CarbonImmutable|null $delivered_at
 * @property CarbonImmutable|null $created_at
 * @property-read WebhookEndpoint|null $endpoint
 */
class WebhookDelivery extends Model
{
    use BelongsToTenant;

    protected $fillable = ['webhook_endpoint_id', 'uuid', 'event', 'payload', 'status', 'attempts', 'response_status', 'error', 'delivered_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'attempts' => 'integer', 'response_status' => 'integer', 'delivered_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<WebhookEndpoint, $this> */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'webhook_endpoint_id');
    }
}
