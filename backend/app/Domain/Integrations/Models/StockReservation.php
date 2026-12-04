<?php

namespace App\Domain\Integrations\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Product;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $account_id
 * @property int $product_id
 * @property string $quantity
 * @property string|null $store
 * @property string|null $external_reference
 * @property string $status
 * @property CarbonImmutable|null $expires_at
 * @property int|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property-read Product|null $product
 * @property-read Account|null $account
 */
class StockReservation extends Model
{
    use BelongsToTenant;

    protected $fillable = ['account_id', 'product_id', 'quantity', 'store', 'external_reference', 'status', 'expires_at', 'created_by'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'expires_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
