<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Models\SubscriptionInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Issues the invoice of one subscription period. Idempotent: a period has
 * at most one invoice (unique subscription_id + period_start).
 */
final class IssueInvoice
{
    public function handle(Subscription $subscription, Carbon $periodStart, Carbon $periodEnd, Carbon $dueOn): SubscriptionInvoice
    {
        return DB::transaction(function () use ($subscription, $periodStart, $periodEnd, $dueOn): SubscriptionInvoice {
            $existing = SubscriptionInvoice::query()
                ->where('subscription_id', $subscription->id)
                ->where('period_start', $periodStart)
                ->first();
            if ($existing !== null) {
                return $existing;
            }

            $invoice = SubscriptionInvoice::query()->create([
                'tenant_id' => $subscription->tenant_id,
                'subscription_id' => $subscription->id,
                // Final number once the id is known.
                'number' => 'tmp-'.bin2hex(random_bytes(8)),
                'plan' => $subscription->plan,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'amount' => $subscription->price,
                'currency' => $subscription->currency,
                'status' => InvoiceStatus::Open,
                'due_on' => $dueOn->toDateString(),
                'gateway' => $subscription->gateway,
            ]);
            $invoice->update(['number' => config('billing.invoice_prefix', 'AVT-').str_pad((string) $invoice->id, 6, '0', STR_PAD_LEFT)]);

            activity('platform')
                ->performedOn($subscription->tenant)
                ->event('invoice_issued')
                ->withProperties(['number' => $invoice->number, 'amount' => $invoice->amount, 'due_on' => $invoice->due_on->toDateString()])
                ->log('Factura de suscripción emitida');

            return $invoice;
        });
    }
}
