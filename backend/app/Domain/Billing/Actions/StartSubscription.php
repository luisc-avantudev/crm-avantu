<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Plans;
use Illuminate\Support\Carbon;

/**
 * Gives a tenant its subscription (one per tenant).
 *
 * A tenant in trial gets a free period until trial_ends_at (billing.trial_days
 * when not set); its first invoice is issued before the trial ends. An active
 * tenant starts paying now: its first invoice is issued right away, unless
 * $issueFirstInvoice is false (tenants that existed before billing).
 */
final readonly class StartSubscription
{
    public function __construct(
        private Plans $plans,
        private BillingGateways $gateways,
        private IssueInvoice $issueInvoice,
    ) {}

    public function handle(Tenant $tenant, string $cycle = 'monthly', bool $issueFirstInvoice = true): Subscription
    {
        $existing = Subscription::query()->where('tenant_id', $tenant->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $now = Carbon::now();
        $trial = $tenant->status === TenantStatus::Trial;
        if ($trial && $tenant->trial_ends_at === null) {
            $tenant->forceFill(['trial_ends_at' => $now->copy()->addDays(max(1, (int) config('billing.trial_days', 14)))])->save();
        }

        $subscription = Subscription::query()->create([
            'tenant_id' => $tenant->id,
            'plan' => $tenant->plan,
            'status' => $trial ? SubscriptionStatus::Trialing : SubscriptionStatus::Active,
            'billing_cycle' => in_array($cycle, Subscription::CYCLES, true) ? $cycle : 'monthly',
            'price' => $this->plans->price($tenant->plan, $cycle),
            'currency' => (string) config('billing.currency', 'COP'),
            'trial_ends_at' => $trial ? $tenant->trial_ends_at : null,
            'current_period_start' => $now,
            'current_period_end' => null,
            'gateway' => $this->gateways->current()->key(),
        ]);

        $periodEnd = $trial ? $tenant->trial_ends_at : $subscription->periodEndFrom($now);
        $subscription->current_period_end = $periodEnd;
        $subscription->save();

        if (! $trial && $issueFirstInvoice && (float) $subscription->price > 0) {
            $this->issueInvoice->handle(
                $subscription,
                $now,
                $subscription->periodEndFrom($now),
                $now->copy()->addDays(max(0, (int) config('billing.issue_days_before', 7))),
            );
        }

        return $subscription;
    }
}
