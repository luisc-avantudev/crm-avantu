<?php

/*
|--------------------------------------------------------------------------
| Subscription billing (phase 9)
|--------------------------------------------------------------------------
|
| Every tenant has one subscription. Invoices are issued a few days before
| each period ends; an invoice left unpaid past its due date makes the
| subscription past due, and after the grace days the tenant is suspended
| until it pays. See docs/billing.md.
|
| The payment gateway is still to be chosen. Until then the "manual" gateway
| is used: the tenant pays by transfer and a superadmin records the payment.
| Any gateway can also confirm payments through the signed webhook
| POST /api/webhooks/billing (HMAC-SHA256 of the body with BILLING_WEBHOOK_SECRET).
|
*/

return [

    'currency' => env('BILLING_CURRENCY', 'COP'),

    'gateway' => env('BILLING_GATEWAY', 'manual'),

    'webhook_secret' => env('BILLING_WEBHOOK_SECRET'),

    // Free trial of a new tenant created in "trial" status.
    'trial_days' => (int) env('BILLING_TRIAL_DAYS', 14),

    // An invoice is issued this many days before the period it pays starts.
    'issue_days_before' => (int) env('BILLING_ISSUE_DAYS_BEFORE', 7),

    // Days after the due date before the tenant is suspended.
    'grace_days' => (int) env('BILLING_GRACE_DAYS', 7),

    'invoice_prefix' => env('BILLING_INVOICE_PREFIX', 'AVT-'),

    // Shown to the tenant on its subscription screen while the gateway is manual.
    'payment_instructions' => env('BILLING_PAYMENT_INSTRUCTIONS', 'Paga por transferencia bancaria y envía el comprobante a tu asesor indicando el número de la factura. Registramos el pago el mismo día hábil.'),

];
