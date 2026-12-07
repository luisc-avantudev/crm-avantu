<?php

namespace App\Domain\Analytics\Support;

use App\Domain\Communications\Models\CommunicationJourney;

/**
 * Control group (holdout) of a journey: a fixed share of accounts that never
 * receive its reminders, so the analytics can measure what the reminders add.
 *
 * Assignment is deterministic per journey and account (a hash, no stored
 * state): an account stays in the same group cycle after cycle, and a new
 * journey draws a new, independent group.
 */
final class Holdout
{
    public const MAX_PERCENT = 50;

    public const DEFAULT_CONVERSION_WINDOW_DAYS = 14;

    /** Reason stored on the suppressed message that marks a control-group exposure. */
    public const REASON = 'holdout';

    public static function percent(CommunicationJourney $journey): int
    {
        return max(0, min(self::MAX_PERCENT, (int) ($journey->settings['holdout_percent'] ?? 0)));
    }

    public static function conversionWindowDays(CommunicationJourney $journey): int
    {
        return max(1, min(90, (int) ($journey->settings['conversion_window_days'] ?? self::DEFAULT_CONVERSION_WINDOW_DAYS)));
    }

    public static function inControl(CommunicationJourney $journey, int $accountId): bool
    {
        $percent = self::percent($journey);

        return $percent > 0 && self::bucket($journey->id, $accountId) < $percent;
    }

    /** 0–99, uniform and stable for a journey and an account. */
    public static function bucket(int $journeyId, int $accountId): int
    {
        return (int) (hexdec(substr(hash('sha256', "holdout:{$journeyId}:{$accountId}"), 0, 8)) % 100);
    }
}
