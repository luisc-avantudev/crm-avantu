<?php

namespace App\Domain\Accounts\Commercial;

use App\Domain\Tenancy\Models\Tenant;

/**
 * Which queues fill the commercial inbox and with what thresholds
 * (tenants.settings.commercial_inbox). Each tenant tunes them without code.
 */
final class InboxSettings
{
    public const QUEUES = ['upcoming_replenishment', 'overdue_repurchase', 'lagging_segments', 'upsell'];

    public const CHANNELS = ['phone', 'email', 'sms', 'whatsapp'];

    public const DEFAULTS = [
        'upcoming_replenishment' => ['enabled' => true, 'days_ahead' => 7],
        'overdue_repurchase' => ['enabled' => true, 'grace_days' => 3, 'max_days_overdue' => 90],
        'lagging_segments' => ['enabled' => false, 'segment_ids' => [], 'days_without_purchase' => 45],
        'upsell' => ['enabled' => false, 'min_orders' => 3, 'max_churn_risk' => 40, 'below_average_ratio' => 0.8],
        'default_channel' => 'phone',
        'default_assignee' => null,
    ];

    /** @return array<string, mixed> */
    public static function of(Tenant $tenant): array
    {
        $stored = $tenant->settings['commercial_inbox'] ?? [];

        return self::merge(self::DEFAULTS, is_array($stored) ? $stored : []);
    }

    /**
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    private static function merge(array $defaults, array $stored): array
    {
        foreach ($defaults as $key => $value) {
            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $defaults[$key] = self::merge($value, is_array($stored[$key] ?? null) ? $stored[$key] : []);
            } elseif (array_key_exists($key, $stored)) {
                $defaults[$key] = $stored[$key];
            }
        }

        return $defaults;
    }
}
