<?php

namespace App\Domain\Integrations\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The tenant's inventory, price and reservation connector.
 *
 * provider: snapshot (stock pushed to the CRM through the sync API, prices from
 * the price lists) or http (a relay that answers availability, prices and,
 * if the source system allows it, reservations). Credentials are encrypted.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $provider
 * @property string $status active | disabled
 * @property array{product_key?: string, per_store?: bool, supports_reservations?: bool, supports_orders?: bool, supports_credit?: bool, endpoint?: string|null} $config
 * @property array{token?: string|null}|null $credentials
 * @property CarbonImmutable|null $last_synced_at
 * @property string|null $last_error
 */
class Integration extends Model
{
    use BelongsToTenant;

    public const PROVIDERS = ['snapshot', 'http'];

    protected $fillable = ['provider', 'status', 'config', 'credentials', 'last_synced_at', 'last_error'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['config' => 'array', 'credentials' => 'encrypted:array', 'last_synced_at' => 'immutable_datetime'];
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** Which product field the source system knows the product by. */
    public function productKey(): string
    {
        return ($this->config['product_key'] ?? 'sku') === 'external_id' ? 'external_id' : 'sku';
    }
}
