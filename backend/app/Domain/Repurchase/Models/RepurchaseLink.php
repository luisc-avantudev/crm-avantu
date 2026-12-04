<?php

namespace App\Domain\Repurchase\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A short, tracked link that opens the store's cart with the customer's
 * habitual product or last basket already in it.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $token
 * @property int $account_id
 * @property int|null $contact_id
 * @property int|null $message_id
 * @property string $mode habitual | basket
 * @property list<array{product_id: int, name: string, key: string, quantity: float}> $items
 * @property string $target_url
 * @property int $clicks
 * @property CarbonImmutable|null $last_clicked_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $created_at
 */
class RepurchaseLink extends Model
{
    use BelongsToTenant;

    public const MODES = ['habitual', 'basket'];

    protected $fillable = ['token', 'account_id', 'contact_id', 'message_id', 'mode', 'items', 'target_url', 'clicks', 'last_clicked_at', 'expires_at'];

    protected function casts(): array
    {
        return ['items' => 'array', 'clicks' => 'integer', 'last_clicked_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
