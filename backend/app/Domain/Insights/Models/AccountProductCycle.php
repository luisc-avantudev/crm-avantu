<?php

namespace App\Domain\Insights\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Product;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountProductCycle extends Model
{
    use BelongsToTenant;

    protected $fillable = ['account_id', 'product_id', 'purchase_count', 'average_days', 'standard_deviation_days', 'pattern', 'cycle_source', 'cycle_days', 'reminder_days', 'last_order_at', 'next_estimated_at', 'reminder_at', 'habitual_brand', 'habitual_presentation', 'substitute_group', 'brand_changed', 'presentation_changed', 'substitute_changed'];

    protected function casts(): array
    {
        return ['average_days' => 'decimal:2', 'standard_deviation_days' => 'decimal:2', 'last_order_at' => 'immutable_datetime', 'next_estimated_at' => 'immutable_datetime', 'reminder_at' => 'immutable_datetime', 'brand_changed' => 'boolean', 'presentation_changed' => 'boolean', 'substitute_changed' => 'boolean'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
