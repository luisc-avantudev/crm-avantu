<?php

namespace App\Domain\Analytics\Actions;

use App\Domain\Insights\Models\Segment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Reads the precalculated analytics (RefreshAnalytics) for the screens and exports.
 * Every table has RLS, and the queries also filter by month range only.
 */
final class AnalyticsQueries
{
    /** Metrics compared month over month and year over year. */
    public const COMPARED = ['orders', 'revenue', 'active_customers', 'new_customers', 'returning_customers', 'repurchase_rate',
        'avg_days_between_purchases', 'recurring_active_customers', 'recovered_accounts', 'estimate_mae_days', 'reminders_sent', 'reminders_converted'];

    private const DECIMALS = ['revenue', 'repurchase_rate', 'avg_days_between_purchases', 'estimate_mae_days', 'estimate_within_tolerance'];

    /**
     * Monthly metrics, each month with the same metrics of the month before and
     * of the same month a year earlier, for comparison.
     *
     * @return list<array<string, mixed>>
     */
    public function monthly(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('analytics_monthly_metrics')
            ->where('month', '>=', $from->subYear()->toDateString())->where('month', '<=', $to->toDateString())
            ->orderBy('month')->get()
            ->mapWithKeys(fn (stdClass $row) => [substr((string) $row->month, 0, 7) => $this->metrics($row)]);

        $result = [];
        foreach ($rows as $month => $metrics) {
            $date = CarbonImmutable::parse($month.'-01')->startOfDay();
            if ($date < $from) {
                continue;
            }
            $previousMonth = $rows->get($date->subMonth()->format('Y-m'));
            $previousYear = $rows->get($date->subYear()->format('Y-m'));
            $result[] = [
                ...$metrics,
                'previous_month' => $previousMonth === null ? null : array_intersect_key($previousMonth, array_flip(self::COMPARED)),
                'previous_year' => $previousYear === null ? null : array_intersect_key($previousYear, array_flip(self::COMPARED)),
            ];
        }

        return $result;
    }

    /**
     * Cohorts by month of first purchase: size and, for each month since,
     * how many of them bought (retention), their orders and revenue.
     *
     * @return list<array{cohort: string, size: int, months: list<array{months_since: int, active_customers: int, retention: float, orders: int, revenue: float}>}>
     */
    public function cohorts(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return array_values(DB::table('analytics_cohorts')
            ->whereBetween('cohort_month', [$from->toDateString(), $to->toDateString()])
            ->orderBy('cohort_month')->orderBy('months_since')->get()
            ->groupBy(fn (stdClass $row) => substr((string) $row->cohort_month, 0, 7))
            ->map(fn ($rows, string $cohort) => [
                'cohort' => $cohort,
                'size' => (int) $rows->max('cohort_size'),
                'months' => array_values($rows->map(fn (stdClass $row) => [
                    'months_since' => (int) $row->months_since,
                    'active_customers' => (int) $row->active_customers,
                    'retention' => $row->cohort_size > 0 ? round(100 * $row->active_customers / $row->cohort_size, 1) : 0.0,
                    'orders' => (int) $row->orders,
                    'revenue' => (float) $row->revenue,
                ])->all()),
            ])->all());
    }

    /**
     * Segment transition matrix over a period: accounts that were in a segment
     * at the start of a month and in another (or the same) at its end.
     *
     * @return array{segments: list<array{id: int|null, name: string}>, cells: list<array{from: int|null, to: int|null, accounts: int}>}
     */
    public function transitions(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $cells = DB::table('analytics_segment_transitions')
            ->whereBetween('month', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('from_segment_id, to_segment_id, sum(accounts)::int AS accounts')
            ->groupBy('from_segment_id', 'to_segment_id')->get();
        $ids = $cells->pluck('from_segment_id')->merge($cells->pluck('to_segment_id'))->filter()->unique();
        $segments = Segment::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
            ->map(fn (Segment $segment) => ['id' => $segment->id, 'name' => $segment->name])->values()->all();
        if ($cells->isNotEmpty()) {
            $segments[] = ['id' => null, 'name' => 'Sin segmento'];
        }

        return [
            'segments' => array_values($segments),
            'cells' => array_values($cells->map(fn (stdClass $cell) => [
                'from' => $cell->from_segment_id === null ? null : (int) $cell->from_segment_id,
                'to' => $cell->to_segment_id === null ? null : (int) $cell->to_segment_id,
                'accounts' => (int) $cell->accounts,
            ])->all()),
        ];
    }

    public function refreshedAt(): ?string
    {
        $value = DB::table('analytics_monthly_metrics')->max('refreshed_at');

        return $value === null ? null : CarbonImmutable::parse($value)->toIso8601String();
    }

    /** @return array<string, mixed> */
    private function metrics(stdClass $row): array
    {
        $metrics = (array) $row;
        unset($metrics['id'], $metrics['tenant_id'], $metrics['refreshed_at']);
        $metrics['month'] = substr((string) $row->month, 0, 7);
        foreach ($metrics as $key => $value) {
            if ($key !== 'month') {
                $metrics[$key] = $value === null ? null : (in_array($key, self::DECIMALS, true) ? (float) $value : (int) $value);
            }
        }

        return $metrics;
    }
}
