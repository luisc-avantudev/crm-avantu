<?php

namespace App\Domain\Communications\Campaigns;

use App\Domain\Communications\Models\Campaign;

/**
 * Opens and clicks of an email campaign as Bridge measures them, the same for SMTP
 * and Mailrelay. A null metric means it is off or Bridge has no coverage for it,
 * never zero, so nulls are kept all the way to the screen.
 */
final class EmailTracking
{
    /** Days Bridge may keep measuring after the send. */
    public const WINDOWS = [7, 15, 30, 60, 90];

    public const DEFAULT_WINDOW = 30;

    /** Counters of GET /campaigns/{id}/tracking that the CRM shows. Totals include the automatic signals. */
    public const COUNTERS = [
        'tracked_sends', 'opens', 'unique_opens', 'automated_opens', 'unknown_opens',
        'clicks', 'unique_clicks', 'automated_clicks', 'likely_human_clicks', 'unknown_clicks',
        'unsubscribed', 'bounced', 'temporary_bounces', 'permanent_bounces', 'spam',
    ];

    /**
     * What is measured and for how long, or null when Bridge did not say.
     *
     * @return array{opens: bool, clicks: bool, window_days: int, revision: int}|null
     */
    public static function policy(mixed $policy): ?array
    {
        if (! is_array($policy) || ! is_bool($policy['opens'] ?? null) || ! is_bool($policy['clicks'] ?? null)) {
            return null;
        }
        $window = $policy['window_days'] ?? null;

        return [
            'opens' => $policy['opens'],
            'clicks' => $policy['clicks'],
            'window_days' => is_int($window) && $window > 0 ? $window : self::DEFAULT_WINDOW,
            'revision' => (int) ($policy['revision'] ?? 0),
        ];
    }

    /**
     * The totals to keep on the local copy of the campaign.
     *
     * @param  array<mixed>  $item
     * @return array<string, int|string|null>
     */
    public static function totals(array $item): array
    {
        $totals = ['last_sync_at' => is_string($item['last_sync_at'] ?? null) ? $item['last_sync_at'] : null];
        foreach (self::COUNTERS as $counter) {
            $totals[$counter] = is_numeric($item[$counter] ?? null) ? (int) $item[$counter] : null;
        }

        return $totals;
    }

    /** Whether opens and clicks of this campaign may still arrive. */
    public static function measuring(Campaign $campaign): bool
    {
        if ($campaign->channel !== 'email' || $campaign->sent_at === null) {
            return false;
        }
        $policy = $campaign->tracking_policy;
        if ($policy !== null && ! $policy['opens'] && ! $policy['clicks']) {
            return false;
        }

        return $campaign->sent_at->copy()->addDays($policy['window_days'] ?? self::DEFAULT_WINDOW)->isFuture();
    }

    /**
     * What the campaign's screens show, or null when the channel is not email or it was not sent.
     *
     * @return array<string, mixed>|null
     */
    public static function results(Campaign $campaign): ?array
    {
        if ($campaign->channel !== 'email' || $campaign->sent_at === null) {
            return null;
        }

        return [
            // Through SMTP, Bridge can only measure HTML emails.
            'measurable' => $campaign->text_format === 'html' || $campaign->smtp_profile_id === null,
            'policy' => $campaign->tracking_policy,
            'totals' => $campaign->tracking === null ? null : [
                ...$campaign->tracking,
                // Opt-outs seen one by one count even when Bridge does not total them.
                'unsubscribed' => $campaign->tracking['unsubscribed'] ?? ($campaign->recipients()->whereNotNull('unsubscribed_at')->count() ?: null),
            ],
        ];
    }
}
