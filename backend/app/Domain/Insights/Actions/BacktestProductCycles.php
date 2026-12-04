<?php

namespace App\Domain\Insights\Actions;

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
        $tenantId = app(TenantContext::class)->getOrFail()->getKey();
        $row = DB::selectOne(<<<'SQL'
WITH purchases AS (
 SELECT o.account_id, i.product_id, o.id AS order_id, o.occurred_at AS purchased_at, p.cycle_days,
        lag(o.occurred_at) OVER (PARTITION BY o.account_id,i.product_id ORDER BY o.occurred_at,o.id) AS previous_at
 FROM orders o JOIN order_items i ON i.tenant_id=o.tenant_id AND i.order_id=o.id
 JOIN products p ON p.tenant_id=i.tenant_id AND p.id=i.product_id
 WHERE o.tenant_id=? AND o.status='completed' AND o.account_id IS NOT NULL AND i.product_id IS NOT NULL
), intervals AS (
 SELECT *, extract(epoch FROM (purchased_at-previous_at))/86400.0 AS gap_days
 FROM purchases WHERE previous_at IS NOT NULL AND purchased_at>previous_at
), predictions AS (
 SELECT *, count(*) OVER w AS prior_intervals,
        avg(gap_days) OVER w AS historical_mean
 FROM intervals WINDOW w AS (PARTITION BY account_id,product_id ORDER BY purchased_at,order_id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING)
), errors AS (
 SELECT abs(extract(epoch FROM (purchased_at - (previous_at +
        (CASE WHEN prior_intervals>=2 THEN historical_mean ELSE cycle_days END) * interval '1 day')))/86400.0) AS error_days
 FROM predictions WHERE prior_intervals>=2 OR cycle_days IS NOT NULL
)
SELECT count(*)::integer AS evaluated_purchases, avg(error_days)::numeric(10,2) AS average_error_days,
       percentile_cont(0.5) WITHIN GROUP (ORDER BY error_days)::numeric(10,2) AS median_error_days
FROM errors
SQL, [$tenantId]);

        return ['evaluated_purchases' => (int) $row->evaluated_purchases, 'average_error_days' => $row->average_error_days === null ? null : (float) $row->average_error_days, 'median_error_days' => $row->median_error_days === null ? null : (float) $row->median_error_days];
    }
}
