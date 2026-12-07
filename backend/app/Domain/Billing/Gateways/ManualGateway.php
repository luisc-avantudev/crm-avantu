<?php

namespace App\Domain\Billing\Gateways;

use App\Domain\Billing\Models\SubscriptionInvoice;

/**
 * No online payment: the tenant pays by transfer following the configured
 * instructions and a superadmin records the payment in the panel.
 */
final class ManualGateway implements BillingGateway
{
    public function key(): string
    {
        return 'manual';
    }

    public function checkoutUrl(SubscriptionInvoice $invoice): ?string
    {
        return null;
    }

    public function instructions(): ?string
    {
        $text = config('billing.payment_instructions');

        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }
}
