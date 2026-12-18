<?php

namespace App\Domain\Communications\Campaigns;

use App\Domain\Communications\Models\Campaign;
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

    /** @return array<string, mixed> */
    public function handle(Campaign $campaign, int $days = self::DEFAULT_DAYS): array
    {
        return [
            'delivery' => $this->delivery($campaign),
            'conversion' => $campaign->sent_at === null ? null : $this->conversion($campaign, $campaign->sent_at, $days),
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
        usort($byStatus, fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return [
            'recipients' => $campaign->recipient_count,
            'delivered' => $delivered,
            // Read (WhatsApp, only people with read receipts on) or opened (email): a minimum, never the full count.
            'read' => $read,
            'read_rate' => $delivered > 0 ? round($read / $delivered, 4) : null,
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
