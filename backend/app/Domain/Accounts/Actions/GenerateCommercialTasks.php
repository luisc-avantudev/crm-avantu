<?php

namespace App\Domain\Accounts\Actions;

use App\Domain\Accounts\Commercial\InboxSettings;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fills the commercial inbox with follow-up tasks, one queue per rule:
 *
 *  - upcoming_replenishment: the reminder date of a purchase cycle is close;
 *  - overdue_repurchase: the estimated repurchase date passed with no new purchase;
 *  - lagging_segments: members of chosen segments that stopped buying;
 *  - upsell: frequent, healthy customers whose average ticket is below the tenant's.
 *
 * Every task has a stable source_key, so running it again never duplicates a
 * task; a cycle task moves from "upcoming" to "overdue" instead of doubling.
 */
final class GenerateCommercialTasks
{
    public function __construct(private readonly TenantContext $context) {}

    /** @return int tasks created */
    public function handle(): int
    {
        $tenant = $this->context->getOrFail();
        $settings = InboxSettings::of($tenant);

        return $this->cycles($tenant->id, $settings)
            + ($settings['lagging_segments']['enabled'] ? $this->laggingSegments($tenant->id, $settings) : 0)
            + ($settings['upsell']['enabled'] ? $this->upsell($tenant->id, $settings) : 0);
    }

    /** @param array<string, mixed> $settings */
    private function cycles(int $tenantId, array $settings): int
    {
        $upcoming = $settings['upcoming_replenishment'];
        $overdue = $settings['overdue_repurchase'];
        $now = now();

        $cycles = AccountProductCycle::query()->with('product:id,name')->get();

        // Tasks of cycles replaced by a newer purchase are closed: the customer already bought.
        // A cycle that lost its estimate (average discarded) is still the same purchase: its task stays.
        $activeKeys = $cycles->map(fn (AccountProductCycle $cycle) => $this->cycleKey($cycle))->all();
        DB::table('account_activities')->where('tenant_id', $tenantId)->where('type', 'task')->whereNull('completed_at')
            ->where('source_key', 'like', 'replenishment-cycle:%')
            ->when($activeKeys !== [], fn ($query) => $query->whereNotIn('source_key', $activeKeys))
            ->update(['completed_at' => $now, 'outcome' => 'purchase', 'outcome_note' => 'Ciclo actualizado tras una nueva compra.', 'updated_at' => $now]);

        $created = 0;
        foreach ($cycles->whereNotNull('reminder_at') as $cycle) {
            $next = $cycle->next_estimated_at;
            $isOverdue = $next !== null && $next->lt($now->copy()->subDays((int) $overdue['grace_days']));
            $queue = match (true) {
                $isOverdue && $overdue['enabled'] && $next->gte($now->copy()->subDays((int) $overdue['max_days_overdue'])) => 'overdue_repurchase',
                ! $isOverdue && $upcoming['enabled'] && $cycle->reminder_at?->lte($now->copy()->addDays((int) $upcoming['days_ahead'])) => 'upcoming_replenishment',
                default => null,
            };
            if ($queue === null) {
                continue;
            }
            $product = $cycle->product->name ?? 'producto habitual';
            $title = $queue === 'overdue_repurchase' ? 'Recompra vencida: '.$product : 'Contactar por reposición: '.$product;
            $description = $queue === 'overdue_repurchase'
                ? 'La fecha estimada de recompra pasó sin una nueva compra.'
                : 'Seguimiento sugerido según el ciclo de compra estimado.';
            $key = $this->cycleKey($cycle);

            $created += $this->createTask($tenantId, $settings, $key, $queue, [
                'account_id' => $cycle->account_id, 'product_id' => $cycle->product_id, 'segment_id' => $this->currentSegment($tenantId, $cycle->account_id),
                'title' => $title, 'description' => $description, 'due_at' => $queue === 'overdue_repurchase' ? $now : $cycle->reminder_at,
            ]);
            // The same cycle moves to the overdue queue when its date passes.
            DB::table('account_activities')->where('tenant_id', $tenantId)->where('source_key', $key)->whereNull('completed_at')
                ->where('queue', '!=', $queue)->update(['queue' => $queue, 'title' => $title, 'description' => $description, 'updated_at' => $now]);
        }

        return $created;
    }

    /** @param array<string, mixed> $settings */
    private function laggingSegments(int $tenantId, array $settings): int
    {
        $rule = $settings['lagging_segments'];
        $segmentIds = array_map('intval', (array) $rule['segment_ids']);
        if ($segmentIds === []) {
            return 0;
        }
        $limit = now()->subDays((int) $rule['days_without_purchase']);

        $members = DB::table('segment_memberships')
            ->join('segments', fn ($join) => $join->on('segments.tenant_id', '=', 'segment_memberships.tenant_id')->on('segments.id', '=', 'segment_memberships.segment_id'))
            ->leftJoin('account_scores', fn ($join) => $join->on('account_scores.tenant_id', '=', 'segment_memberships.tenant_id')->on('account_scores.account_id', '=', 'segment_memberships.account_id'))
            ->where('segment_memberships.tenant_id', $tenantId)
            ->whereIn('segment_memberships.segment_id', $segmentIds)
            ->whereNull('segment_memberships.exited_at')
            ->where(fn ($query) => $query->whereNull('account_scores.last_order_at')->orWhere('account_scores.last_order_at', '<', $limit))
            ->get(['segment_memberships.segment_id', 'segment_memberships.account_id', 'segments.name', 'account_scores.last_order_at']);

        $created = 0;
        foreach ($members as $member) {
            $last = $member->last_order_at === null ? 'none' : Carbon::parse($member->last_order_at)->format('Ymd');
            $created += $this->createTask($tenantId, $settings, "lagging-segment:{$member->segment_id}:{$member->account_id}:{$last}", 'lagging_segments', [
                'account_id' => $member->account_id, 'segment_id' => $member->segment_id, 'product_id' => null,
                'title' => 'Reactivar cuenta del segmento '.$member->name,
                'description' => $member->last_order_at === null
                    ? 'La cuenta no tiene compras registradas.'
                    : 'Sin compras desde el '.Carbon::parse($member->last_order_at)->toDateString().'.',
                'due_at' => now(),
            ]);
        }

        return $created;
    }

    /** @param array<string, mixed> $settings */
    private function upsell(int $tenantId, array $settings): int
    {
        $rule = $settings['upsell'];
        $average = (float) DB::table('account_scores')->where('tenant_id', $tenantId)->where('total_orders', '>', 0)->avg('average_order_value');
        if ($average <= 0) {
            return 0;
        }
        $candidates = DB::table('account_scores')->where('tenant_id', $tenantId)
            ->where('total_orders', '>=', (int) $rule['min_orders'])
            ->where('churn_risk', '<=', (float) $rule['max_churn_risk'])
            ->where('average_order_value', '<', $average * (float) $rule['below_average_ratio'])
            ->get(['account_id', 'average_order_value']);

        $created = 0;
        $period = now()->format('Ym');
        foreach ($candidates as $candidate) {
            $created += $this->createTask($tenantId, $settings, "upsell:{$candidate->account_id}:{$period}", 'upsell', [
                'account_id' => $candidate->account_id, 'product_id' => null, 'segment_id' => $this->currentSegment($tenantId, (int) $candidate->account_id),
                'title' => 'Potencial de subir el ticket',
                'description' => sprintf('Compra seguido, pero su ticket promedio (%s) está por debajo del promedio de la empresa (%s).',
                    number_format((float) $candidate->average_order_value, 0, ',', '.'), number_format($average, 0, ',', '.')),
                'due_at' => now()->addDays(3),
            ]);
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $task
     */
    private function createTask(int $tenantId, array $settings, string $key, string $queue, array $task): int
    {
        $now = now();

        return DB::table('account_activities')->insertOrIgnore([
            ...$task,
            'tenant_id' => $tenantId,
            'type' => 'task',
            'queue' => $queue,
            'channel' => $settings['default_channel'],
            'assigned_to' => $settings['default_assignee'],
            'source_key' => $key,
            'occurred_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function cycleKey(AccountProductCycle $cycle): string
    {
        return 'replenishment-cycle:'.$cycle->account_id.':'.$cycle->product_id.':'.$cycle->last_order_at?->format('YmdHis');
    }

    private function currentSegment(int $tenantId, int $accountId): ?int
    {
        $segment = DB::table('segment_memberships')->where('tenant_id', $tenantId)->where('account_id', $accountId)
            ->whereNull('exited_at')->orderByDesc('entered_at')->value('segment_id');

        return $segment === null ? null : (int) $segment;
    }
}
