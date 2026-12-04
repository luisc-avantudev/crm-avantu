<?php

namespace App\Domain\Integrations\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An HTTPS URL of the tenant that receives the CRM's events, signed with its own secret.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $url
 * @property string|null $description
 * @property string $secret
 * @property list<string> $events
 * @property bool $is_active
 * @property int $consecutive_failures
 * @property CarbonImmutable|null $last_delivery_at
 * @property CarbonImmutable|null $created_at
 */
class WebhookEndpoint extends Model
{
    use BelongsToTenant;

    /** After this many deliveries in a row fail for good, the endpoint is turned off. */
    public const MAX_FAILURES = 20;

    protected $fillable = ['url', 'description', 'secret', 'events', 'is_active', 'consecutive_failures', 'last_delivery_at'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'events' => 'array', 'is_active' => 'boolean', 'consecutive_failures' => 'integer', 'last_delivery_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return HasMany<WebhookDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    public function listensTo(string $event): bool
    {
        return in_array('*', $this->events, true) || in_array($event, $this->events, true);
    }
}
