<?php

namespace App\Domain\Communications\Campaigns;

use App\Domain\Communications\Models\Campaign;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a sent campaign achieved: how its messages went (from the statuses Bridge
 * reported) and whether the people who received it bought more than the control
 * group, which received nothing, in the days after sending.
 */
final class CampaignResults
{
    public const DEFAULT_DAYS = 14;

    /** Statuses of messages that never left: still waiting, skipped or cancelled. */
    private const NOT_SENT = ['pending', 'queued', 'scheduled', 'reserved', 'sending', 'skipped', 'cancelled'];

    /** Up to this many hours after the send the timeline goes by hour, then by day. */
    private const HOURLY_SPAN = 72;

    /** @return array<string, mixed> */
    public function handle(Campaign $campaign, int $days = self::DEFAULT_DAYS): array
    {
        return [
            'delivery' => $this->delivery($campaign),
            'conversion' => $campaign->sent_at === null ? null : $this->conversion($campaign, $campaign->sent_at, $days),
            'metrics' => $campaign->sent_at === null ? null : $this->metrics($campaign, $campaign->sent_at),
            'tracking' => EmailTracking::results($campaign),
            'recipients_synced_at' => $campaign->recipients_synced_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function delivery(Campaign $campaign): array
    {
        $rows = $campaign->recipients()->where('is_holdout', false)
            ->selectRaw('status, count(*) AS total, coalesce(sum(charged_cost), 0) AS cost')
            ->groupBy('status')->get();
        $byStatus = [];
        $delivered = 0;
        $read = 0;
        $failed = 0;
        $cost = 0.0;
        foreach ($rows as $row) {
            $status = (string) $row->getAttribute('status');
            $total = (int) $row->getAttribute('total');
            $byStatus[] = ['status' => $status, 'label' => RecipientStatus::label($status), 'total' => $total];
            $delivered += in_array($status, RecipientStatus::DELIVERED, true) ? $total : 0;
            $read += in_array($status, RecipientStatus::READ, true) ? $total : 0;
            $failed += in_array($status, RecipientStatus::FAILED, true) ? $total : 0;
            $cost += (float) $row->getAttribute('cost');
        }
        $sends = $delivered;
        if ($campaign->channel === 'email') {
            $read = $campaign->tracking['unique_opens'] ?? $campaign->recipients()->where('is_holdout', false)->whereNotNull('read_at')->count();
            // An SMTP server confirms no delivery: Bridge's base for the rate is the emails it measured.
            $sends = $campaign->tracking['tracked_sends'] ?? $delivered;
        }
        usort($byStatus, fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return [
            'recipients' => $campaign->recipient_count,
            'delivered' => $delivered,
            // Read (WhatsApp, only people with read receipts on) or opened (email): a minimum, never the full count.
            'read' => (int) $read,
            'read_rate' => $sends > 0 ? round((int) $read / (int) $sends, 4) : null,
            'failed' => $failed,
            'charged_cost' => round($cost, 2),
            'by_status' => $byStatus,
        ];
    }

    /**
     * Completed purchases from the send until N days later (or now), per group.
     * Lift is the difference in conversion between recipients and the control group.
     *
     * @return array<string, mixed>
     */
    private function conversion(Campaign $campaign, Carbon $from, int $days): array
    {
        $until = $from->copy()->addDays($days);
        $end = $until->isFuture() ? now() : $until;
        $rows = DB::select(<<<'SQL'
SELECT r.is_holdout,
       count(DISTINCT r.account_id) AS accounts,
       count(DISTINCT o.account_id) AS buyers,
       count(o.id) AS orders,
       coalesce(sum(o.total), 0) AS revenue
FROM (SELECT DISTINCT account_id, is_holdout FROM campaign_recipients
      WHERE tenant_id = ? AND campaign_id = ? AND account_id IS NOT NULL) r
LEFT JOIN orders o ON o.tenant_id = ? AND o.account_id = r.account_id AND o.status = 'completed'
                  AND o.occurred_at >= ? AND o.occurred_at < ?
GROUP BY r.is_holdout
SQL, [$campaign->tenant_id, $campaign->id, $campaign->tenant_id, $from, $end]);

        $groups = ['recipients' => $this->group(null), 'holdout' => $this->group(null)];
        foreach ($rows as $row) {
            $groups[$row->is_holdout ? 'holdout' : 'recipients'] = $this->group($row);
        }
        $rate = $groups['recipients']['rate'];
        $control = $groups['holdout']['accounts'] > 0 ? $groups['holdout']['rate'] : null;
        $perAccount = fn (array $group): float => $group['accounts'] > 0 ? $group['revenue'] / $group['accounts'] : 0.0;

        return [
            'days' => $days,
            'from' => $from->toIso8601String(),
            'until' => $until->toIso8601String(),
            'complete' => ! $until->isFuture(),
            'recipients' => $groups['recipients'],
            'holdout' => $groups['holdout'],
            'lift_points' => $control === null ? null : round(($rate - $control) * 100, 1),
            'incremental_revenue' => $control === null ? null
                : round(($perAccount($groups['recipients']) - $perAccount($groups['holdout'])) * $groups['recipients']['accounts'], 2),
        ];
    }

    /**
     * The campaign metrics drawn in its detail: the funnel from recipients to read
     * messages, how many accounts it reached, when deliveries and reads came in
     * (by hour for the first three days, by day afterwards, in the tenant's time
     * zone) and the most common reasons for failure. Only what Bridge reported:
     * reads exist only where the channel reports them.
     *
     * @return array<string, mixed>
     */
    private function metrics(Campaign $campaign, Carbon $sentAt): array
    {
        $base = fn () => $campaign->recipients()->where('is_holdout', false);
        $list = fn (array $values): string => '{'.implode(',', $values).'}';
        [$notSent, $delivered, $read, $failed] = [$list(self::NOT_SENT), $list(RecipientStatus::DELIVERED), $list(RecipientStatus::READ), $list(RecipientStatus::FAILED)];
        // An opened email keeps its delivery status: read_at tells it was opened.
        $isRead = 'status = ANY(?::text[])'.($campaign->channel === 'email' ? ' OR read_at IS NOT NULL' : '');
        $totals = $base()->selectRaw('count(*) AS recipients')
            ->selectRaw('count(*) FILTER (WHERE NOT (status = ANY(?::text[]))) AS sent', [$notSent])
            ->selectRaw('count(*) FILTER (WHERE status = ANY(?::text[])) AS delivered', [$delivered])
            ->selectRaw("count(*) FILTER (WHERE {$isRead}) AS read", [$read])
            ->selectRaw("count(*) FILTER (WHERE status IN ('clicked', 'replied')) AS clicked")
            ->selectRaw("count(*) FILTER (WHERE status = 'replied') AS replied")
            ->selectRaw('count(*) FILTER (WHERE status = ANY(?::text[])) AS failed', [$failed])
            ->selectRaw('count(DISTINCT account_id) AS accounts')
            ->selectRaw('count(DISTINCT account_id) FILTER (WHERE status = ANY(?::text[])) AS accounts_reached', [$delivered])
            ->selectRaw("count(DISTINCT account_id) FILTER (WHERE {$isRead}) AS accounts_read", [$read])
            ->toBase()->first();
        $count = fn (string $key): int => (int) ($totals->{$key} ?? 0);

        $failures = $base()->whereIn('status', RecipientStatus::FAILED)
            ->selectRaw("coalesce(nullif(error, ''), status) AS reason, count(*) AS total")
            ->groupBy('reason')->orderByDesc('total')->limit(5)->toBase()->get()
            ->map(fn (object $row): array => [
                'reason' => RecipientStatus::LABELS[$row->reason] ?? (string) $row->reason,
                'total' => (int) $row->total,
            ])->all();

        return [
            'funnel' => [
                'recipients' => $count('recipients'),
                'sent' => $count('sent'),
                'delivered' => $count('delivered'),
                'read' => (int) ($campaign->tracking['unique_opens'] ?? $count('read')),
                'clicked' => (int) ($campaign->tracking['unique_clicks'] ?? $count('clicked')),
                'replied' => $count('replied'),
                'failed' => $count('failed'),
            ],
            'reach' => [
                'accounts' => $count('accounts'),
                'reached' => $count('accounts_reached'),
                'read' => $count('accounts_read'),
            ],
            'timeline' => $this->timeline($campaign, $sentAt),
            'failures' => $failures,
        ];
    }

    /**
     * Deliveries and reads per hour (or per day) since the send, with the gaps
     * filled with zeros so the chart keeps its time scale.
     *
     * @return array{unit: string, timezone: string, buckets: list<array{at: string, delivered: int, read: int}>}
     */
    private function timeline(Campaign $campaign, Carbon $sentAt): array
    {
        $timezone = (string) (Tenant::query()->whereKey($campaign->tenant_id)->value('timezone') ?: config('app.timezone'));
        $last = $campaign->recipients()->where('is_holdout', false)
            ->selectRaw('max(greatest(delivered_at, read_at)) AS last')->toBase()->value('last');
        $end = $last !== null ? Carbon::parse($last) : $sentAt->copy();
        $unit = $sentAt->diffInHours($end, true) <= self::HOURLY_SPAN ? 'hour' : 'day';

        $counts = [];
        foreach (['delivered' => 'delivered_at', 'read' => 'read_at'] as $key => $column) {
            $rows = $campaign->recipients()->where('is_holdout', false)->whereNotNull($column)
                ->selectRaw("to_char(date_trunc('{$unit}', greatest({$column}, ?) AT TIME ZONE 'UTC' AT TIME ZONE ?), 'YYYY-MM-DD\"T\"HH24:MI') AS bucket, count(*) AS total", [$sentAt, $timezone])
                ->groupBy('bucket')->toBase()->get();
            foreach ($rows as $row) {
                $counts[$row->bucket][$key] = (int) $row->total;
            }
        }

        $buckets = [];
        $cursor = $sentAt->copy()->setTimezone($timezone)->startOf($unit);
        $stop = $end->copy()->setTimezone($timezone)->startOf($unit);
        // At most 90 buckets: a later straggler does not stretch the chart to months.
        for ($i = 0; $cursor->lte($stop) && $i < 90; $i++, $cursor->add(1, $unit)) {
            $key = $cursor->format('Y-m-d\\TH:i');
            $buckets[] = [
                'at' => $cursor->toIso8601String(),
                'delivered' => $counts[$key]['delivered'] ?? 0,
                'read' => $counts[$key]['read'] ?? 0,
            ];
        }

        return ['unit' => $unit, 'timezone' => $timezone, 'buckets' => $buckets];
    }

    /** @return array{accounts: int, buyers: int, orders: int, revenue: float, rate: float} */
    private function group(?object $row): array
    {
        $accounts = (int) ($row->accounts ?? 0);
        $buyers = (int) ($row->buyers ?? 0);

        return [
            'accounts' => $accounts,
            'buyers' => $buyers,
            'orders' => (int) ($row->orders ?? 0),
            'revenue' => round((float) ($row->revenue ?? 0), 2),
            'rate' => $accounts > 0 ? round($buyers / $accounts, 4) : 0.0,
        ];
    }
}
