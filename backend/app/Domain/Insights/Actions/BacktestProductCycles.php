<?php

namespace App\Domain\Insights\Actions;

use App\Domain\Insights\Support\CycleSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class BacktestProductCycles
{
    /**
     * Average absolute error in days between the estimated and the real next purchase.
     *
     * @return array{evaluated_purchases: int, average_error_days: float|null, median_error_days: float|null}
     */
    public function handle(): array
    {
        $tenant = app(TenantContext::class)->getOrFail();
        $row = DB::selectOne('WITH '.CycleSettings::productCyclesCte('?').<<<'SQL'
, purchases AS (
 SELECT DISTINCT o.account_id, i.product_id, (o.occurred_at AT TIME ZONE ?)::date AS purchase_day
 FROM orders o JOIN order_items i ON i.tenant_id=o.tenant_id AND i.order_id=o.id
 WHERE o.tenant_id=? AND o.status='completed' AND o.account_id IS NOT NULL AND i.product_id IS NOT NULL
), gaps AS (
 SELECT *, purchase_day - lag(purchase_day) OVER (PARTITION BY account_id,product_id ORDER BY purchase_day) AS gap_days
 FROM purchases
), intervals AS (
 SELECT g.*, c.cycle_days, c.minimum_days
 FROM gaps g JOIN product_cycles c ON c.product_id=g.product_id WHERE g.gap_days IS NOT NULL
), predictions AS (
 SELECT *, count(*) OVER w AS prior_intervals,
        avg(gap_days) OVER w AS historical_mean
 FROM intervals WINDOW w AS (PARTITION BY account_id,product_id ORDER BY purchase_day ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING)
), errors AS (
 SELECT abs(gap_days - CASE WHEN prior_intervals>=2 AND historical_mean>=minimum_days THEN historical_mean ELSE cycle_days END) AS error_days
 FROM predictions WHERE (prior_intervals>=2 AND historical_mean>=minimum_days) OR cycle_days IS NOT NULL
)
SELECT count(*)::integer AS evaluated_purchases, avg(error_days)::numeric(10,2) AS average_error_days,
       percentile_cont(0.5) WITHIN GROUP (ORDER BY error_days)::numeric(10,2) AS median_error_days
FROM errors
SQL, [...CycleSettings::of($tenant)->bindings(), $tenant->getKey(), $tenant->timezone ?: 'UTC', $tenant->getKey()]);

        return ['evaluated_purchases' => (int) $row->evaluated_purchases, 'average_error_days' => $row->average_error_days === null ? null : (float) $row->average_error_days, 'median_error_days' => $row->median_error_days === null ? null : (float) $row->median_error_days];
    }
}
