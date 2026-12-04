<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use BelongsToTenant;

    protected $fillable = ['source', 'external_id', 'account_id', 'channel', 'store', 'status', 'currency', 'occurred_at', 'subtotal', 'discount_total', 'total', 'margin', 'promotion', 'source_payload'];

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime', 'subtotal' => 'decimal:2', 'discount_total' => 'decimal:2', 'total' => 'decimal:2', 'margin' => 'decimal:2', 'promotion' => 'array', 'source_payload' => 'array'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
