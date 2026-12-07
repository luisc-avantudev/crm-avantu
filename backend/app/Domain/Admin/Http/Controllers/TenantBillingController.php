<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Billing\Actions\ReconcileSubscription;
use App\Domain\Billing\Actions\RecordPayment;
use App\Domain\Billing\Actions\RunBilling;
use App\Domain\Billing\Actions\StartSubscription;
use App\Domain\Billing\Actions\VoidInvoice;
use App\Domain\Billing\Http\Resources\SubscriptionInvoiceResource;
use App\Domain\Billing\Http\Resources\SubscriptionResource;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Models\SubscriptionInvoice;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Superadmin: a tenant's subscription, its invoices and payments.
 *
 * @tags Superadmin
 */
class TenantBillingController extends Controller
{
    /**
     * Subscription and invoices of a tenant.
     *
     * @response array{data: array{subscription: SubscriptionResource, invoices: list<SubscriptionInvoiceResource>}}
     */
    public function show(Tenant $tenant, StartSubscription $start): JsonResponse
    {
        $subscription = $this->subscription($tenant, $start);

        return response()->json(['data' => [
            'subscription' => new SubscriptionResource($subscription),
            'invoices' => SubscriptionInvoiceResource::collection($subscription->invoices()->limit(36)->get()),
        ]]);
    }

    /**
     * Change the billing cycle, a negotiated price, the trial end or the billing details.
     * A new price applies from the next invoice.
     */
    public function update(Request $request, Tenant $tenant, StartSubscription $start, ReconcileSubscription $reconcile): SubscriptionResource
    {
        $data = $request->validate([
            'billing_cycle' => ['sometimes', Rule::in(Subscription::CYCLES)],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:999999999999'],
            'trial_ends_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'billing_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'billing_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'billing_tax_id' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $subscription = $this->subscription($tenant, $start);
        $subscription->fill(Arr::except($data, ['trial_ends_at']));
        if (array_key_exists('trial_ends_at', $data) && $data['trial_ends_at'] !== null && $subscription->status->value === 'trialing') {
            $end = Carbon::parse($data['trial_ends_at']);
            $subscription->trial_ends_at = $end;
            $subscription->current_period_end = $end;
            $tenant->forceFill(['trial_ends_at' => $end])->save();
        }
        $subscription->save();

        activity('platform')->performedOn($tenant)->event('subscription_updated')
            ->withProperties(['changes' => Arr::except($subscription->getChanges(), ['updated_at'])])
            ->log('Suscripción actualizada');

        return new SubscriptionResource($reconcile->handle($subscription));
    }

    /** Record the payment of an invoice (transfer, cash, a gateway without webhook). */
    public function pay(Request $request, Tenant $tenant, SubscriptionInvoice $invoice, RecordPayment $recordPayment): SubscriptionInvoiceResource
    {
        abort_unless($invoice->tenant_id === $tenant->id, 404);
        $data = $request->validate([
            'payment_method' => ['required', 'string', 'max:60'],
            'reference' => ['nullable', 'string', 'max:255'],
            'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);

        return new SubscriptionInvoiceResource($recordPayment->handle(
            $invoice,
            $data['payment_method'],
            $data['reference'] ?? null,
            isset($data['paid_at']) ? Carbon::parse($data['paid_at']) : null,
            'superadmin',
        ));
    }

    /** Void an open invoice. */
    public function void(Request $request, Tenant $tenant, SubscriptionInvoice $invoice, VoidInvoice $voidInvoice): SubscriptionInvoiceResource
    {
        abort_unless($invoice->tenant_id === $tenant->id, 404);
        $data = $request->validate(['notes' => ['required', 'string', 'max:500']]);

        return new SubscriptionInvoiceResource($voidInvoice->handle($invoice, $data['notes']));
    }

    /**
     * Run the billing cycle now for every tenant (it also runs every day at 05:00).
     *
     * @response array{data: array{subscriptions: int, started: int}}
     */
    public function run(RunBilling $run): JsonResponse
    {
        return response()->json(['data' => $run->handle()]);
    }

    private function subscription(Tenant $tenant, StartSubscription $start): Subscription
    {
        return Subscription::query()->where('tenant_id', $tenant->id)->first() ?? $start->handle($tenant, issueFirstInvoice: false);
    }
}
