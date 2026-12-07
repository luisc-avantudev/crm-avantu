<?php

namespace App\Domain\Billing\Enums;

enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Suspended = 'suspended';
    case Canceled = 'canceled';

    /** Statuses in which the billing run keeps issuing invoices. */
    public function bills(): bool
    {
        return in_array($this, [self::Trialing, self::Active, self::PastDue], true);
    }
}
