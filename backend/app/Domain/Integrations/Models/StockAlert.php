<?php

namespace App\Domain\Integrations\Models;

use App\Domain\Accounts\Models\Product;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product that is out of stock while customers are expected to buy it soon.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $product_id
 * @property string $store
 * @property string|null $quantity
 * @property int $demand_accounts customers whose estimated repurchase falls within the horizon
 * @property string $demand_units units they usually buy
 * @property int $horizon_days
 * @property CarbonImmutable $opened_at
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable $evaluated_at
 * @property-read Product|null $product
 */
class StockAlert extends Model
{
    use BelongsToTenant;

    protected $fillable = ['product_id', 'store', 'quantity', 'demand_accounts', 'demand_units', 'horizon_days', 'opened_at', 'resolved_at', 'evaluated_at'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'demand_units' => 'decimal:3', 'demand_accounts' => 'integer', 'horizon_days' => 'integer', 'opened_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime', 'evaluated_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
