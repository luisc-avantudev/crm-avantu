<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Models\Subscription;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Plans;

/**
 * Keeps the subscription in line with the tenant's plan and billing cycle.
 * The new price applies from the next invoice; invoices already issued keep theirs.
 */
final readonly class ChangeSubscriptionPlan
{
    public function __construct(private Plans $plans, private StartSubscription $start) {}

    public function handle(Tenant $tenant, ?string $cycle = null, ?float $price = null): Subscription
    {
        $subscription = Subscription::query()->where('tenant_id', $tenant->id)->first() ?? $this->start->handle($tenant, $cycle ?? 'monthly');
        $cycle = in_array($cycle, Subscription::CYCLES, true) ? $cycle : $subscription->billing_cycle;

        $subscription->fill([
            'plan' => $tenant->plan,
            'billing_cycle' => $cycle,
            'price' => $price ?? $this->plans->price($tenant->plan, $cycle),
        ])->save();

        return $subscription;
    }
}
