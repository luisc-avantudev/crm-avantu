<?php

namespace App\Domain\Insights\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $account_id
 * @property string $churn_risk
 * @property string $second_purchase_probability
 * @property string $promo_sensitivity
 * @property string $priority
 * @property int $total_orders
 * @property string $average_order_value
 * @property CarbonImmutable|null $last_order_at
 * @property array<string, mixed> $components
 * @property CarbonImmutable|null $calculated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AccountScore extends Model
{
    use BelongsToTenant;

    protected $fillable = ['account_id', 'churn_risk', 'second_purchase_probability', 'promo_sensitivity', 'priority', 'total_orders', 'average_order_value', 'last_order_at', 'components', 'calculated_at'];

    protected function casts(): array
    {
        return ['churn_risk' => 'decimal:2', 'second_purchase_probability' => 'decimal:2', 'promo_sensitivity' => 'decimal:2', 'priority' => 'decimal:2', 'average_order_value' => 'decimal:2', 'total_orders' => 'integer', 'last_order_at' => 'immutable_datetime', 'calculated_at' => 'immutable_datetime', 'components' => 'array'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
