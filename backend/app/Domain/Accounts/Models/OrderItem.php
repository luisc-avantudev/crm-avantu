<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $order_id
 * @property int|null $product_id
 * @property int|null $pet_record_id
 * @property string|null $external_id
 * @property string|null $sku
 * @property string $product_name
 * @property string $quantity
 * @property string $list_price
 * @property string $unit_price
 * @property string $discount
 * @property string $total
 * @property array<string, mixed>|null $promotion
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $category
 * @property string|null $brand
 * @property string|null $presentation
 */
class OrderItem extends Model
{
    use BelongsToTenant;

    protected $fillable = ['order_id', 'product_id', 'pet_record_id', 'external_id', 'sku', 'product_name', 'category', 'brand', 'presentation', 'quantity', 'list_price', 'unit_price', 'discount', 'total', 'promotion'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'list_price' => 'decimal:2', 'unit_price' => 'decimal:2', 'discount' => 'decimal:2', 'total' => 'decimal:2', 'promotion' => 'array'];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
