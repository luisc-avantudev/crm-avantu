<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A tenant's subscription to the platform. Platform table (no RLS): always
 * query it by tenant_id explicitly from tenant endpoints.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $plan
 * @property SubscriptionStatus $status
 * @property string $billing_cycle monthly|yearly
 * @property string $price
 * @property string $currency
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $current_period_start
 * @property Carbon|null $current_period_end
 * @property Carbon|null $past_due_since
 * @property Carbon|null $suspended_at
 * @property Carbon|null $canceled_at
 * @property string $gateway
 * @property string|null $gateway_ref
 * @property string|null $billing_name
 * @property string|null $billing_email
 * @property string|null $billing_tax_id
 * @property-read Tenant $tenant
 */
class Subscription extends Model
{
    public const CYCLES = ['monthly', 'yearly'];

    protected $fillable = [
        'tenant_id', 'plan', 'status', 'billing_cycle', 'price', 'currency', 'trial_ends_at',
        'current_period_start', 'current_period_end', 'past_due_since', 'suspended_at', 'canceled_at',
        'gateway', 'gateway_ref', 'billing_name', 'billing_email', 'billing_tax_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'price' => 'decimal:2',
            'trial_ends_at' => 'datetime',
            'current_period_start' => 'datetime',
            'current_period_end' => 'datetime',
            'past_due_since' => 'datetime',
            'suspended_at' => 'datetime',
            'canceled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return HasMany<SubscriptionInvoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(SubscriptionInvoice::class)->orderByDesc('period_start')->orderByDesc('id');
    }

    /** The end of a period that starts at $start, per the billing cycle. */
    public function periodEndFrom(Carbon $start): Carbon
    {
        return $this->billing_cycle === 'yearly' ? $start->copy()->addYearNoOverflow() : $start->copy()->addMonthNoOverflow();
    }

    /** The oldest open invoice past its due date, if any. */
    public function oldestOverdueInvoice(?Carbon $today = null): ?SubscriptionInvoice
    {
        return SubscriptionInvoice::query()
            ->where('subscription_id', $this->id)
            ->where('status', InvoiceStatus::Open)
            ->where('due_on', '<', ($today ?? now())->toDateString())
            ->orderBy('due_on')
            ->first();
    }
}
