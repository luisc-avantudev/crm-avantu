<?php

namespace App\Domain\Billing\Http\Controllers;

use App\Domain\Billing\Actions\StartSubscription;
use App\Domain\Billing\Http\Resources\SubscriptionInvoiceResource;
use App\Domain\Billing\Http\Resources\SubscriptionResource;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Models\SubscriptionInvoice;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The tenant's own subscription and invoices. Also reachable while the
 * tenant is suspended, so its administrators can see what to pay.
 * Subscriptions are platform tables: always filtered by the current tenant.
 *
 * @tags Suscripción
 */
class BillingController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * Subscription, latest invoices and how to pay.
     *
     * @response array{data: array{subscription: SubscriptionResource, invoices: list<SubscriptionInvoiceResource>, balance_due: float}}
     */
    public function show(StartSubscription $start): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $subscription = $this->subscription($start);
        $invoices = SubscriptionInvoice::query()->where('tenant_id', $subscription->tenant_id)
            ->orderByDesc('period_start')->orderByDesc('id')->limit(24)->get();

        return response()->json(['data' => [
            'subscription' => new SubscriptionResource($subscription),
            'invoices' => SubscriptionInvoiceResource::collection($invoices),
            'balance_due' => (float) SubscriptionInvoice::query()->where('tenant_id', $subscription->tenant_id)->where('status', 'open')->sum('amount'),
        ]]);
    }

    /** Who the invoices are made out to. */
    public function update(Request $request, StartSubscription $start): SubscriptionResource
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $data = $request->validate([
            'billing_name' => ['required', 'string', 'max:255'],
            'billing_email' => ['required', 'email', 'max:255'],
            'billing_tax_id' => ['nullable', 'string', 'max:40'],
        ]);
        $subscription = $this->subscription($start);
        $subscription->update($data);

        activity('settings')
            ->performedOn($this->context->getOrFail())
            ->event('billing_details_updated')
            ->log('Datos de facturación actualizados');

        return new SubscriptionResource($subscription);
    }

    private function subscription(StartSubscription $start): Subscription
    {
        $tenant = $this->context->getOrFail();

        return Subscription::query()->where('tenant_id', $tenant->id)->first() ?? $start->handle($tenant, issueFirstInvoice: false);
    }
}
