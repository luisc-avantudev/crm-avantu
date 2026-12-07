<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\SubscriptionInvoice;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Marks an invoice as paid (by a superadmin or the gateway's webhook) and
 * reconciles its subscription: a suspended tenant that is up to date again
 * is reactivated right away.
 */
final readonly class RecordPayment
{
    public function __construct(private ReconcileSubscription $reconcile) {}

    public function handle(SubscriptionInvoice $invoice, ?string $method = null, ?string $reference = null, ?Carbon $paidAt = null, ?string $source = null): SubscriptionInvoice
    {
        if ($invoice->status === InvoiceStatus::Paid) {
            return $invoice;
        }
        if ($invoice->status === InvoiceStatus::Void) {
            throw ValidationException::withMessages(['invoice' => 'La factura está anulada.']);
        }

        $invoice->update([
            'status' => InvoiceStatus::Paid,
            'paid_at' => $paidAt ?? Carbon::now(),
            'payment_method' => $method,
            'gateway_ref' => $reference ?? $invoice->gateway_ref,
        ]);

        activity('platform')
            ->performedOn($invoice->subscription->tenant)
            ->event('invoice_paid')
            ->withProperties(['number' => $invoice->number, 'amount' => $invoice->amount, 'method' => $method, 'reference' => $reference, 'source' => $source])
            ->log('Pago de suscripción registrado');

        $this->reconcile->handle($invoice->subscription);

        return $invoice->refresh();
    }
}
