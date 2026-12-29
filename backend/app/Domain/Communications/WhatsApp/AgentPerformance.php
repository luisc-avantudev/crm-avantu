<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Audit\Models\Activity;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * How each agent handles the conversations stored in the CRM (Bridge line).
 *
 * A reply is the first message sent after the customer wrote, and its time runs
 * from the customer's first unanswered message. Messages that failed and
 * reactions count for neither side. See docs/integrations/bridge.md.
 */
final class AgentPerformance
{
    private const EMPTY = [
        'conversations' => 0, 'messages' => 0, 'replies' => 0, 'median_reply_seconds' => null, 'late_replies' => 0,
        'resolved' => 0, 'open' => 0, 'waiting' => 0, 'oldest_waiting_at' => null,
    ];

    public function __construct(private readonly Tenant $tenant, private readonly BridgeLine $line) {}

    /**
     * `open`, `waiting` and `oldest_waiting_at` are the situation now; the rest is the period.
     * The agent without id gathers unassigned conversations and messages the CRM cannot attribute.
     *
     * @param  CarbonImmutable  $until  exclusive
     * @return array{agents: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function between(CarbonImmutable $from, CarbonImmutable $until): array
    {
        $rows = [];
        $totals = self::EMPTY;
        foreach ($this->sent($from, $until) as $row) {
            $values = [
                'conversations' => (int) $row->conversations,
                'messages' => (int) $row->messages,
                'replies' => (int) $row->replies,
                'median_reply_seconds' => $row->median_seconds === null ? null : (int) round((float) $row->median_seconds),
                'late_replies' => (int) $row->late_replies,
            ];
            if ((int) $row->is_total === 1) {
                $totals = [...$totals, ...$values];
            } else {
                $rows[(int) $row->sent_by] = $values;
            }
        }
        foreach ($this->resolved($from, $until) as $agent => $count) {
            $rows[$agent]['resolved'] = $count;
            $totals['resolved'] += $count;
        }
        foreach ($this->current() as $row) {
            $oldest = $row->oldest === null ? null : CarbonImmutable::parse($row->oldest)->utc()->toIso8601String();
            $agent = (int) $row->assigned_to;
            $rows[$agent] = [...($rows[$agent] ?? []), 'open' => (int) $row->open, 'waiting' => (int) $row->waiting, 'oldest_waiting_at' => $oldest];
            $totals['open'] += (int) $row->open;
            $totals['waiting'] += (int) $row->waiting;
            $totals['oldest_waiting_at'] = $oldest === null ? $totals['oldest_waiting_at'] : min($oldest, $totals['oldest_waiting_at'] ?? $oldest);
        }

        $names = User::query()->whereIn('id', array_keys($rows))->pluck('name', 'id');
        $agents = [];
        foreach ($rows as $id => $values) {
            $agents[] = ['id' => $id === 0 ? null : $id, 'name' => $names[$id] ?? null, ...self::EMPTY, ...$values];
        }
        // People first, the busiest on top.
        usort($agents, fn (array $a, array $b): int => [$a['id'] === null, $b['conversations'], $b['open'], $a['name']] <=> [$b['id'] === null, $a['conversations'], $a['open'], $b['name']]);

        return ['agents' => $agents, 'totals' => $totals];
    }

    /** @return array<int, \stdClass> one row per sender, and the total: a conversation answered by two people counts once there */
    private function sent(CarbonImmutable $from, CarbonImmutable $until): array
    {
        [$start, $end] = [$from->utc()->toIso8601String(), $until->utc()->toIso8601String()];

        return DB::select(<<<'SQL'
            WITH touched AS (
                SELECT DISTINCT m.conversation_id
                FROM whatsapp_messages m
                JOIN whatsapp_conversations c ON c.id = m.conversation_id AND c.tenant_id = m.tenant_id
                WHERE m.tenant_id = ? AND c.phone_number_id = ? AND m.direction = 'outgoing' AND m.occurred_at >= ? AND m.occurred_at < ?
            ), timeline AS (
                SELECT conversation_id, sent_by, direction, occurred_at,
                    count(*) FILTER (WHERE direction = 'outgoing') OVER (
                        PARTITION BY conversation_id ORDER BY occurred_at, id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING
                    ) AS turn
                FROM whatsapp_messages
                WHERE tenant_id = ? AND conversation_id IN (SELECT conversation_id FROM touched)
                    AND type <> 'reaction' AND status IS DISTINCT FROM 'failed' AND occurred_at < ?
            ), answered AS (
                SELECT *, occurred_at - min(occurred_at) FILTER (WHERE direction = 'incoming') OVER (PARTITION BY conversation_id, turn) AS delay
                FROM timeline
            )
            SELECT sent_by, GROUPING(sent_by) AS is_total, count(*) AS messages, count(DISTINCT conversation_id) AS conversations, count(delay) AS replies,
                percentile_cont(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM delay)) AS median_seconds,
                count(*) FILTER (WHERE delay > interval '24 hours') AS late_replies
            FROM answered
            WHERE direction = 'outgoing' AND occurred_at >= ?
            GROUP BY GROUPING SETS ((sent_by), ())
            SQL, [$this->tenant->id, $this->line->id, $start, $end, $this->tenant->id, $end, $start]);
    }

    /** @return array<int, int> conversations each person marked as resolved, from the audit log */
    private function resolved(CarbonImmutable $from, CarbonImmutable $until): array
    {
        return Activity::query()
            ->join('whatsapp_conversations as c', fn ($join) => $join->on('c.tenant_id', '=', 'activity_log.tenant_id')
                ->whereRaw("c.id = (activity_log.properties->>'conversation_id')::bigint"))
            ->where('c.phone_number_id', $this->line->id)
            ->where('activity_log.log_name', 'conversations')
            ->where('activity_log.event', 'whatsapp_conversation_updated')
            ->whereRaw("activity_log.properties->>'status' = 'resolved'")
            ->where('activity_log.created_at', '>=', $from->utc())->where('activity_log.created_at', '<', $until->utc())
            ->groupBy('activity_log.causer_id')
            ->selectRaw('activity_log.causer_id, count(DISTINCT c.id) AS total')
            ->toBase()->get()->mapWithKeys(fn (object $row): array => [(int) $row->causer_id => (int) $row->total])->all();
    }

    /** @return array<int, \stdClass> open conversations per assigned agent, and how many have the customer waiting */
    private function current(): array
    {
        return DB::select(<<<'SQL'
            SELECT c.assigned_to, count(*) AS open, count(w.since) AS waiting, min(w.since) AS oldest
            FROM whatsapp_conversations c
            LEFT JOIN LATERAL (
                SELECT min(i.occurred_at) AS since
                FROM whatsapp_messages i
                WHERE i.tenant_id = c.tenant_id AND i.conversation_id = c.id AND i.direction = 'incoming' AND i.type <> 'reaction'
                    AND i.occurred_at > coalesce((
                        SELECT max(o.occurred_at) FROM whatsapp_messages o
                        WHERE o.tenant_id = c.tenant_id AND o.conversation_id = c.id AND o.direction = 'outgoing'
                            AND o.type <> 'reaction' AND o.status IS DISTINCT FROM 'failed'
                    ), '-infinity')
            ) w ON true
            WHERE c.tenant_id = ? AND c.phone_number_id = ? AND c.status = 'open' AND c.last_message_at IS NOT NULL
            GROUP BY c.assigned_to
            SQL, [$this->tenant->id, $this->line->id]);
    }
}
