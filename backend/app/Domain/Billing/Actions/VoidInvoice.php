<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\SubscriptionInvoice;
use Illuminate\Validation\ValidationException;

/**
 * Cancels an open invoice (a billing mistake, a courtesy period). The
 * subscription is reconciled: if it was the overdue one, the tenant is up to date.
 */
final readonly class VoidInvoice
{
    public function __construct(private ReconcileSubscription $reconcile) {}

    public function handle(SubscriptionInvoice $invoice, ?string $notes = null): SubscriptionInvoice
    {
        if ($invoice->status !== InvoiceStatus::Open) {
            throw ValidationException::withMessages(['invoice' => 'Solo se anulan facturas pendientes.']);
        }

        $invoice->update(['status' => InvoiceStatus::Void, 'notes' => $notes ?? $invoice->notes]);

        activity('platform')
            ->performedOn($invoice->subscription->tenant)
            ->event('invoice_voided')
            ->withProperties(['number' => $invoice->number, 'notes' => $notes])
            ->log('Factura de suscripción anulada');

        $this->reconcile->handle($invoice->subscription);

        return $invoice->refresh();
    }
}
