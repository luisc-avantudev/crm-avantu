<?php

namespace App\Domain\Billing\Http\Controllers;

use App\Domain\Billing\Actions\RecordPayment;
use App\Domain\Billing\Models\SubscriptionInvoice;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Payment confirmations from the gateway (or the adapter in front of it):
 * {"invoice": "AVT-000001", "status": "paid", "reference": "...", "method": "...", "paid_at": "..."}
 * signed with X-Billing-Signature: hex HMAC-SHA256 of the raw body and
 * BILLING_WEBHOOK_SECRET. Idempotent: a repeated notification changes nothing.
 *
 * @tags Suscripción
 */
class BillingWebhookController extends Controller
{
    public function __invoke(Request $request, RecordPayment $recordPayment): JsonResponse
    {
        $secret = config('billing.webhook_secret');
        abort_if(! is_string($secret) || $secret === '', 404);

        $signature = (string) $request->header('X-Billing-Signature');
        abort_unless(hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature), 401, 'Firma inválida.');

        $data = $request->validate([
            'invoice' => ['required', 'string', 'max:30'],
            'status' => ['required', 'in:paid,failed'],
            'reference' => ['nullable', 'string', 'max:255'],
            'method' => ['nullable', 'string', 'max:60'],
            'paid_at' => ['nullable', 'date'],
        ]);

        $invoice = SubscriptionInvoice::query()->where('number', $data['invoice'])->first();
        abort_if($invoice === null, 404, 'Factura no encontrada.');

        if ($data['status'] === 'paid') {
            $recordPayment->handle($invoice, $data['method'] ?? null, $data['reference'] ?? null, isset($data['paid_at']) ? Carbon::parse($data['paid_at']) : null, 'webhook');
        } else {
            activity('platform')->performedOn($invoice->subscription->tenant)->event('invoice_payment_failed')
                ->withProperties(['number' => $invoice->number, 'reference' => $data['reference'] ?? null])
                ->log('Pago de suscripción rechazado por la pasarela');
        }

        return response()->json(['data' => ['invoice' => $invoice->number, 'status' => $invoice->refresh()->status->value]]);
    }
}
