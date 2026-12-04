<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
