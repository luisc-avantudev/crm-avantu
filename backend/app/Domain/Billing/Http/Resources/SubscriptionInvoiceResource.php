<?php

namespace App\Domain\Billing\Http\Resources;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Models\SubscriptionInvoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin SubscriptionInvoice
 */
class SubscriptionInvoiceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'plan' => $this->plan,
            'period_start' => $this->period_start->toIso8601String(),
            'period_end' => $this->period_end->toIso8601String(),
            'amount' => (float) $this->amount,
            'currency' => $this->currency,
            /** @var 'open'|'paid'|'void' */
            'status' => $this->status->value,
            'overdue' => $this->isOverdue(),
            'due_on' => $this->due_on->toDateString(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'payment_method' => $this->payment_method,
            'gateway_ref' => $this->gateway_ref,
            'notes' => $this->notes,
            'checkout_url' => $this->status === InvoiceStatus::Open ? app(BillingGateways::class)->get($this->gateway)->checkoutUrl($this->resource) : null,
        ];
    }
}
