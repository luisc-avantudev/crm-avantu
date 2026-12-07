<?php

namespace App\Domain\Analytics\Support;

use App\Domain\Tenancy\Models\Tenant;

/**
 * Definitions behind the analytics (tenants.settings.analytics), tunable per tenant.
 */
final readonly class AnalyticsSettings
{
    public const DEFAULTS = ['inactive_days' => 90, 'active_window_days' => 90, 'accuracy_tolerance_days' => 7, 'attribution_days' => 30];

    public function __construct(
        /** A purchase after this many days without buying counts as a recovered account. */
        public int $inactiveDays,
        /** A repeat customer is "recurring active" while their last purchase is within this window. */
        public int $activeWindowDays,
        /** An estimated purchase date within this many days of the real one counts as accurate. */
        public int $accuracyToleranceDays,
        /** A recovered account counts as recovered after a reminder if one was sent this many days before. */
        public int $attributionDays,
    ) {}

    public static function of(Tenant $tenant): self
    {
        return self::fromArray(is_array($tenant->settings['analytics'] ?? null) ? $tenant->settings['analytics'] : []);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $value = fn (string $key, int $min, int $max): int => max($min, min($max, (int) ($data[$key] ?? self::DEFAULTS[$key])));

        return new self($value('inactive_days', 15, 730), $value('active_window_days', 15, 730), $value('accuracy_tolerance_days', 1, 60), $value('attribution_days', 1, 90));
    }

    /** @return array{inactive_days: int, active_window_days: int, accuracy_tolerance_days: int, attribution_days: int} */
    public function toArray(): array
    {
        return ['inactive_days' => $this->inactiveDays, 'active_window_days' => $this->activeWindowDays, 'accuracy_tolerance_days' => $this->accuracyToleranceDays, 'attribution_days' => $this->attributionDays];
    }
}
