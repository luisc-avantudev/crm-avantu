<?php

namespace App\Domain\Sales\Models;

use App\Domain\Accounts\Models\Product;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $quote_id
 * @property int|null $product_id
 * @property string|null $sku
 * @property string $description
 * @property string $quantity
 * @property string $list_price
 * @property string $unit_price
 * @property string $discount_percent
 * @property string $tax_percent
 * @property string $subtotal
 * @property string $discount
 * @property string $tax
 * @property string $total
 * @property int $position
 * @property-read Product|null $product
 */
class QuoteItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['quote_id', 'product_id', 'sku', 'description', 'quantity', 'list_price', 'unit_price', 'discount_percent', 'tax_percent', 'subtotal', 'discount', 'tax', 'total', 'position'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3', 'list_price' => 'decimal:2', 'unit_price' => 'decimal:2', 'discount_percent' => 'decimal:2',
            'tax_percent' => 'decimal:2', 'subtotal' => 'decimal:2', 'discount' => 'decimal:2', 'tax' => 'decimal:2', 'total' => 'decimal:2', 'position' => 'integer',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
