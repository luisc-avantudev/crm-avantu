<?php

namespace App\Domain\Repurchase\Models;

use App\Domain\Accounts\Models\Product;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Who bought this product or category is offered that product or category."
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property int|null $if_product_id
 * @property string|null $if_category
 * @property int|null $suggest_product_id
 * @property string|null $suggest_category
 * @property array{within_days?: int, min_days_since?: int, segment_id?: int|null} $conditions
 * @property int $priority
 * @property bool $is_active
 * @property-read Product|null $ifProduct
 * @property-read Product|null $suggestProduct
 */
class CrossSellRule extends Model
{
    use BelongsToTenant;

    protected $fillable = ['name', 'if_product_id', 'if_category', 'suggest_product_id', 'suggest_category', 'conditions', 'priority', 'is_active'];

    protected function casts(): array
    {
        return ['conditions' => 'array', 'priority' => 'integer', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<Product, $this> */
    public function ifProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'if_product_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function suggestProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'suggest_product_id');
    }
}
