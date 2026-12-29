<?php

namespace App\Domain\Insights\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Product;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $account_id
 * @property int $product_id
 * @property int $purchase_count
 * @property string|null $average_days
 * @property string|null $standard_deviation_days
 * @property string $pattern
 * @property bool $average_discarded the average is below the minimum, so it is not used
 * @property string $cycle_source
 * @property int|null $cycle_days
 * @property int|null $reminder_days
 * @property CarbonImmutable|null $last_order_at
 * @property CarbonImmutable|null $next_estimated_at
 * @property CarbonImmutable|null $reminder_at
 * @property string|null $habitual_brand
 * @property string|null $habitual_presentation
 * @property string|null $substitute_group
 * @property bool $brand_changed
 * @property bool $presentation_changed
 * @property bool $substitute_changed
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AccountProductCycle extends Model
{
    use BelongsToTenant;

    protected $fillable = ['account_id', 'product_id', 'purchase_count', 'average_days', 'standard_deviation_days', 'pattern', 'average_discarded', 'cycle_source', 'cycle_days', 'reminder_days', 'last_order_at', 'next_estimated_at', 'reminder_at', 'habitual_brand', 'habitual_presentation', 'substitute_group', 'brand_changed', 'presentation_changed', 'substitute_changed'];

    protected function casts(): array
    {
        return ['average_discarded' => 'boolean', 'average_days' => 'decimal:2', 'standard_deviation_days' => 'decimal:2', 'last_order_at' => 'immutable_datetime', 'next_estimated_at' => 'immutable_datetime', 'reminder_at' => 'immutable_datetime', 'brand_changed' => 'boolean', 'presentation_changed' => 'boolean', 'substitute_changed' => 'boolean'];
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
