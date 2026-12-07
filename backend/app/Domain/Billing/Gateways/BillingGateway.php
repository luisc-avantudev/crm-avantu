<?php

namespace App\Domain\Billing\Gateways;

use App\Domain\Billing\Models\SubscriptionInvoice;

/**
 * Where tenants pay their invoices. The gateway is still to be chosen
 * (README, section 15): an adapter for it implements this contract and is
 * registered in BillingGateways. Payments are confirmed through the signed
 * webhook (BillingWebhookController) or recorded by a superadmin.
 */
interface BillingGateway
{
    public function key(): string;

    /** A page where the tenant pays this invoice, or null when it pays some other way. */
    public function checkoutUrl(SubscriptionInvoice $invoice): ?string;

    /** How to pay, shown to the tenant when there is no checkout page. */
    public function instructions(): ?string;
}
