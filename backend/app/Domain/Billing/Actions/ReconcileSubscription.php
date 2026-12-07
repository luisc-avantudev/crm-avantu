<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Models\SubscriptionInvoice;
use App\Domain\Tenancy\Enums\TenantStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Brings one subscription up to date (daily billing run, and after every
 * payment or voided invoice):
 *
 * 1. Starts the next period when the current one ended and the next one is
 *    paid (or the plan is free). A trial that ends with its first period
 *    paid becomes active.
 * 2. Issues the invoice of the next period billing.issue_days_before days
 *    before the current one ends; it is due when the period starts.
 * 3. An unpaid invoice past its due date makes the subscription past due;
 *    billing.grace_days later the tenant is suspended. Once nothing is
 *    overdue the subscription and the tenant are active again.
 *
 * A superadmin who reactivates a tenant by hand overrides the suspension
 * until the next overdue invoice.
 */
final readonly class ReconcileSubscription
{
    public function __construct(private IssueInvoice $issueInvoice) {}

    public function handle(Subscription $subscription, ?Carbon $now = null): Subscription
    {
        $now ??= Carbon::now();

        return DB::transaction(function () use ($subscription, $now): Subscription {
            /** @var Subscription $subscription */
            $subscription = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
            if ($subscription->status === SubscriptionStatus::Canceled) {
                return $subscription;
            }

            $this->rollOver($subscription, $now);
            $this->issueNext($subscription, $now);
            $this->updateStanding($subscription, $now);

            return $subscription;
        });
    }

    private function rollOver(Subscription $subscription, Carbon $now): void
    {
        $free = (float) $subscription->price <= 0;

        for ($guard = 0; $guard < 60 && $subscription->current_period_end !== null && $subscription->current_period_end->lte($now); $guard++) {
            $start = $subscription->current_period_end->copy();
            $paid = SubscriptionInvoice::query()
                ->where('subscription_id', $subscription->id)
                ->where('period_start', $start)
                ->where('status', InvoiceStatus::Paid)
                ->first();
            if ($paid === null && ! $free) {
                break;
            }

            $subscription->current_period_start = $start;
            $subscription->current_period_end = $paid->period_end ?? $subscription->periodEndFrom($start);
            if ($subscription->status === SubscriptionStatus::Trialing) {
                $subscription->status = SubscriptionStatus::Active;
                $tenant = $subscription->tenant;
                if ($tenant->status === TenantStatus::Trial) {
                    $tenant->forceFill(['status' => TenantStatus::Active])->save();
                    activity('platform')->performedOn($tenant)->event('trial_converted')->log('Prueba convertida en suscripción activa');
                }
            }
            $subscription->save();
        }
    }

    private function issueNext(Subscription $subscription, Carbon $now): void
    {
        if (! $subscription->status->bills() || (float) $subscription->price <= 0 || $subscription->current_period_end === null) {
            return;
        }
        $issueFrom = $subscription->current_period_end->copy()->subDays(max(0, (int) config('billing.issue_days_before', 7)));
        if ($issueFrom->gt($now)) {
            return;
        }
        $start = $subscription->current_period_end->copy();
        $this->issueInvoice->handle($subscription, $start, $subscription->periodEndFrom($start), $start);
    }

    private function updateStanding(Subscription $subscription, Carbon $now): void
    {
        $overdue = $subscription->oldestOverdueInvoice($now);
        $tenant = $subscription->tenant;

        if ($overdue === null) {
            if (in_array($subscription->status, [SubscriptionStatus::PastDue, SubscriptionStatus::Suspended], true)) {
                $wasSuspended = $subscription->status === SubscriptionStatus::Suspended;
                $inTrial = $subscription->trial_ends_at?->gt($now) ?? false;
                $subscription->forceFill([
                    'status' => $inTrial ? SubscriptionStatus::Trialing : SubscriptionStatus::Active,
                    'past_due_since' => null,
                    'suspended_at' => null,
                ])->save();
                if ($wasSuspended && $tenant->status === TenantStatus::Suspended) {
                    $tenant->forceFill(['status' => $inTrial ? TenantStatus::Trial : TenantStatus::Active])->save();
                    activity('platform')->performedOn($tenant)->event('tenant_reactivated')->log('Empresa reactivada al quedar al día con su suscripción');
                }
            }

            return;
        }

        if (in_array($subscription->status, [SubscriptionStatus::Trialing, SubscriptionStatus::Active], true)) {
            $subscription->forceFill([
                'status' => SubscriptionStatus::PastDue,
                'past_due_since' => $overdue->due_on->copy()->addDay()->startOfDay(),
            ])->save();
            activity('platform')->performedOn($tenant)->event('subscription_past_due')
                ->withProperties(['invoice' => $overdue->number])->log('Suscripción en mora');
        }

        $graceEnds = $subscription->past_due_since?->copy()->addDays(max(0, (int) config('billing.grace_days', 7)));
        if ($subscription->status === SubscriptionStatus::PastDue && $graceEnds !== null && $graceEnds->lte($now)) {
            $subscription->forceFill(['status' => SubscriptionStatus::Suspended, 'suspended_at' => $now])->save();
            if ($tenant->status !== TenantStatus::Suspended) {
                $tenant->forceFill(['status' => TenantStatus::Suspended])->save();
            }
            activity('platform')->performedOn($tenant)->event('tenant_suspended_for_nonpayment')
                ->withProperties(['invoice' => $overdue->number])->log('Empresa suspendida por falta de pago');
        }
    }
}
