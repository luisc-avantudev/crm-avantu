<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;

/**
 * Daily billing run (scheduler, billing:run): every tenant gets a
 * subscription if it has none (tenants created before billing start
 * without a backdated invoice) and every subscription is reconciled.
 */
final readonly class RunBilling
{
    public function __construct(
        private StartSubscription $start,
        private ReconcileSubscription $reconcile,
    ) {}

    /** @return array{subscriptions: int, started: int} */
    public function handle(?Carbon $now = null): array
    {
        $started = 0;
        Tenant::query()->whereDoesntHave('subscription')->orderBy('id')->each(function (Tenant $tenant) use (&$started): void {
            $this->start->handle($tenant, issueFirstInvoice: false);
            $started++;
        });

        $count = 0;
        Subscription::query()->where('status', '!=', SubscriptionStatus::Canceled)->orderBy('id')
            ->each(function (Subscription $subscription) use ($now, &$count): void {
                $this->reconcile->handle($subscription, $now);
                $count++;
            });

        return ['subscriptions' => $count, 'started' => $started];
    }
}
