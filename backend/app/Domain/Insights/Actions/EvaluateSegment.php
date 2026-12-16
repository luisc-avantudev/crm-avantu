<?php

namespace App\Domain\Insights\Actions;

use App\Domain\Accounts\Models\Account;
use App\Domain\Insights\Models\Segment;
use App\Domain\Insights\Segments\SegmentRules;
use Illuminate\Support\Facades\DB;

/**
 * Turns a segment's JSON rules into a query and records who enters and leaves.
 */
final class EvaluateSegment
{
    /** @param list<int>|null $accountIds only re-evaluate these accounts (incremental) */
    public function handle(Segment $segment, ?array $accountIds = null): int
    {
        $query = Account::query()->leftJoin('account_scores', function ($join): void {
            $join->on('account_scores.account_id', '=', 'accounts.id')->on('account_scores.tenant_id', '=', 'accounts.tenant_id');
        });
        if ($accountIds !== null) {
            $query->whereIn('accounts.id', array_map('intval', $accountIds));
        }
        (new SegmentRules)->apply($query, $segment->rules);

        $matches = $query->distinct()->pluck('accounts.id')->map(fn (mixed $id): int => (int) $id)->values()->all();
        $this->recordMemberships($segment, array_values($matches), $accountIds);

        return count($matches);
    }

    /**
     * @param  list<int>  $matches
     * @param  list<int>|null  $accountIds
     */
    private function recordMemberships(Segment $segment, array $matches, ?array $accountIds): void
    {
        $tenantId = $segment->tenant_id;
        $segmentId = $segment->id;

        DB::transaction(function () use ($segment, $matches, $accountIds, $tenantId, $segmentId): void {
            $current = DB::table('segment_memberships')->where('tenant_id', $tenantId)->where('segment_id', $segmentId)->whereNull('exited_at');
            if ($accountIds !== null) {
                $current->whereIn('account_id', array_map('intval', $accountIds));
            }
            $existing = $current->pluck('account_id')->map(fn (mixed $id): int => (int) $id)->all();
            $now = now();

            $leaving = array_values(array_diff($existing, $matches));
            if ($leaving !== []) {
                DB::table('segment_memberships')->where('tenant_id', $tenantId)->where('segment_id', $segmentId)
                    ->whereNull('exited_at')->whereIn('account_id', $leaving)->update(['exited_at' => $now, 'updated_at' => $now]);
            }
            $snapshot = json_encode(['rules' => $segment->rules], JSON_THROW_ON_ERROR);
            $entering = array_map(fn (int $accountId): array => [
                'tenant_id' => $tenantId, 'segment_id' => $segmentId, 'account_id' => $accountId,
                'entered_at' => $now, 'snapshot' => $snapshot, 'created_at' => $now, 'updated_at' => $now,
            ], array_values(array_diff($matches, $existing)));
            foreach (array_chunk($entering, 500) as $chunk) {
                DB::table('segment_memberships')->insert($chunk);
            }
            $segment->forceFill(['evaluated_at' => $now])->save();
        });
    }
}
