<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\InvoiceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An invoice of a tenant's subscription: it pays one period in advance.
 * Platform table (no RLS), like subscriptions.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $subscription_id
 * @property string $number
 * @property string $plan
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property string $amount
 * @property string $currency
 * @property InvoiceStatus $status
 * @property Carbon $due_on
 * @property Carbon|null $paid_at
 * @property string $gateway
 * @property string|null $gateway_ref
 * @property string|null $payment_method
 * @property string|null $notes
 * @property-read Subscription $subscription
 */
class SubscriptionInvoice extends Model
{
    protected $fillable = [
        'tenant_id', 'subscription_id', 'number', 'plan', 'period_start', 'period_end', 'amount', 'currency',
        'status', 'due_on', 'paid_at', 'gateway', 'gateway_ref', 'payment_method', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'amount' => 'decimal:2',
            'due_on' => 'date',
            'paid_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function isOverdue(?Carbon $today = null): bool
    {
        return $this->status === InvoiceStatus::Open && $this->due_on->lt(($today ?? now())->copy()->startOfDay());
    }
}
