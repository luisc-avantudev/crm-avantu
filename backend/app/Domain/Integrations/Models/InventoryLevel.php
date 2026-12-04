<?php

namespace App\Domain\Integrations\Models;

use App\Domain\Accounts\Models\Product;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $product_id
 * @property string $store '' means all stores together
 * @property string $quantity
 * @property string $reserved
 * @property string $source
 * @property CarbonImmutable $synced_at
 * @property-read Product|null $product
 */
class InventoryLevel extends Model
{
    use BelongsToTenant;

    protected $fillable = ['product_id', 'store', 'quantity', 'reserved', 'source', 'synced_at'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'reserved' => 'decimal:3', 'synced_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
