<?php

namespace App\Domain\Billing\Http\Resources;

use App\Domain\Billing\Gateways\BillingGateways;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Tenancy\Plans;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Subscription
 */
class SubscriptionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $graceDays = max(0, (int) config('billing.grace_days', 7));

        return [
            'plan' => $this->plan,
            'plan_label' => app(Plans::class)->label($this->plan),
            /** @var 'trialing'|'active'|'past_due'|'suspended'|'canceled' */
            'status' => $this->status->value,
            /** @var 'monthly'|'yearly' */
            'billing_cycle' => $this->billing_cycle,
            'price' => (float) $this->price,
            'currency' => $this->currency,
            'trial_ends_at' => $this->trial_ends_at?->toIso8601String(),
            'current_period_start' => $this->current_period_start?->toIso8601String(),
            'current_period_end' => $this->current_period_end?->toIso8601String(),
            'past_due_since' => $this->past_due_since?->toIso8601String(),
            /**
             * Day (Y-m-d) a past due subscription is suspended if it does not pay.
             *
             * @var string|null
             */
            'suspends_on' => $this->past_due_since?->copy()->addDays($graceDays)->toDateString(),
            'suspended_at' => $this->suspended_at?->toIso8601String(),
            'gateway' => $this->gateway,
            'payment_instructions' => app(BillingGateways::class)->get($this->gateway)->instructions(),
            'billing_name' => $this->billing_name,
            'billing_email' => $this->billing_email,
            'billing_tax_id' => $this->billing_tax_id,
        ];
    }
}
