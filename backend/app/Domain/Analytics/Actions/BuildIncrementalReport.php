<?php

namespace App\Domain\Analytics\Actions;

use App\Domain\Analytics\Support\Holdout;
use App\Domain\Communications\Models\CommunicationJourney;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What the reminders added over a period: for each journey, the conversion
 * and revenue of the accounts that got the reminder (treatment) against the
 * accounts held out (control), and the incremental conversions and revenue
 * that difference implies for the treated accounts.
 *
 * Significance is a two-proportion z-test on the conversion rates.
 */
final class BuildIncrementalReport
{
    /** Below this many units in either group the result is shown but flagged as a small sample. */
    public const MIN_GROUP_SIZE = 30;

    /** @return array<string, mixed> */
    public function handle(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('analytics_journey_results')
            ->whereBetween('month', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('journey_id, "group", sum(units)::int AS units, sum(delivered)::int AS delivered, sum(replied)::int AS replied, sum(converted)::int AS converted, sum(revenue) AS revenue')
            ->groupBy('journey_id', 'group')
            ->get();
        $journeys = CommunicationJourney::query()->whereIn('id', $rows->pluck('journey_id')->unique())->get()->keyBy('id');

        $results = [];
        foreach ($rows->groupBy('journey_id') as $journeyId => $groups) {
            $journey = $journeys->get($journeyId);
            $results[] = [
                'journey' => ['id' => (int) $journeyId, 'name' => $journey->name ?? 'Recorrido eliminado', 'channel' => $journey?->channel,
                    'holdout_percent' => $journey ? Holdout::percent($journey) : null,
                    'conversion_window_days' => $journey ? Holdout::conversionWindowDays($journey) : null],
                ...$this->compare($groups->firstWhere('group', 'treatment'), $groups->firstWhere('group', 'control')),
            ];
        }
        usort($results, fn (array $a, array $b) => $b['treatment']['units'] <=> $a['treatment']['units']);

        $total = $this->compare(
            $this->sum($rows->where('group', 'treatment')),
            $this->sum($rows->where('group', 'control')),
        );
        // The overall increment adds up each journey's own increment: pooling the
        // groups directly would mix journeys with different holdout shares.
        $measured = array_filter($results, fn (array $row) => $row['incremental_conversions'] !== null);
        $total['incremental_conversions'] = $measured === [] ? null : round(array_sum(array_column($measured, 'incremental_conversions')), 1);
        $total['incremental_revenue'] = $measured === [] ? null : round(array_sum(array_column($measured, 'incremental_revenue')), 2);

        return [
            'period' => ['from' => $from->format('Y-m'), 'to' => $to->format('Y-m')],
            'total' => $total,
            'journeys' => $results,
            'refreshed_at' => DB::table('analytics_monthly_metrics')->max('refreshed_at') ?? DB::table('analytics_journey_results')->max('refreshed_at'),
        ];
    }

    /** @param iterable<stdClass> $rows */
    private function sum(iterable $rows): ?stdClass
    {
        $sum = null;
        foreach ($rows as $row) {
            $sum ??= (object) ['units' => 0, 'delivered' => 0, 'replied' => 0, 'converted' => 0, 'revenue' => 0.0];
            foreach (['units', 'delivered', 'replied', 'converted'] as $key) {
                $sum->{$key} += (int) $row->{$key};
            }
            $sum->revenue += (float) $row->revenue;
        }

        return $sum;
    }

    /** @return array<string, mixed> */
    private function compare(?stdClass $treatment, ?stdClass $control): array
    {
        $t = $this->group($treatment);
        $c = $this->group($control);
        $measurable = $t['units'] > 0 && $c['units'] > 0;
        $lift = $measurable ? $t['conversion_rate'] - $c['conversion_rate'] : null;

        return [
            'treatment' => $t,
            'control' => $c,
            'lift_points' => $lift === null ? null : round($lift, 2),
            'relative_lift' => $measurable && $c['conversion_rate'] > 0 ? round(100 * $lift / $c['conversion_rate'], 1) : null,
            'incremental_conversions' => $measurable ? round($lift / 100 * $t['units'], 1) : null,
            'incremental_revenue' => $measurable ? round(($t['revenue_per_unit'] - $c['revenue_per_unit']) * $t['units'], 2) : null,
            'p_value' => $measurable ? $this->pValue($t['converted'], $t['units'], $c['converted'], $c['units']) : null,
            'small_sample' => $t['units'] < self::MIN_GROUP_SIZE || $c['units'] < self::MIN_GROUP_SIZE,
        ];
    }

    /** @return array{units: int, delivered: int, replied: int, converted: int, conversion_rate: float, revenue: float, revenue_per_unit: float} */
    private function group(?stdClass $row): array
    {
        $units = (int) ($row->units ?? 0);
        $converted = (int) ($row->converted ?? 0);
        $revenue = (float) ($row->revenue ?? 0);

        return [
            'units' => $units, 'delivered' => (int) ($row->delivered ?? 0), 'replied' => (int) ($row->replied ?? 0), 'converted' => $converted,
            'conversion_rate' => $units > 0 ? round(100 * $converted / $units, 2) : 0.0,
            'revenue' => round($revenue, 2),
            'revenue_per_unit' => $units > 0 ? round($revenue / $units, 2) : 0.0,
        ];
    }

    /** Two-sided p-value of a two-proportion z-test. */
    private function pValue(int $x1, int $n1, int $x2, int $n2): ?float
    {
        $pooled = ($x1 + $x2) / ($n1 + $n2);
        $se = sqrt($pooled * (1 - $pooled) * (1 / $n1 + 1 / $n2));
        if ($se == 0.0) {
            return null;
        }
        $z = abs($x1 / $n1 - $x2 / $n2) / $se;

        return round(2 * (1 - $this->normalCdf($z)), 4);
    }

    /** Standard normal CDF (Abramowitz–Stegun 7.1.26, error < 1.5e-7). */
    private function normalCdf(float $z): float
    {
        $x = abs($z) / M_SQRT2;
        $t = 1 / (1 + 0.3275911 * $x);
        $erf = 1 - ((((1.061405429 * $t - 1.453152027) * $t + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t * exp(-$x * $x);

        return 0.5 * (1 + ($z < 0 ? -$erf : $erf));
    }
}
