<?php

namespace App\Domain\Analytics\Actions;

use App\Domain\Analytics\Support\AnalyticsSettings;
use App\Domain\Analytics\Support\Holdout;
use App\Domain\Insights\Support\CycleSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Rebuilds the precalculated analytics of the current tenant (the "materialized
 * views" of phase 7): monthly metrics, cohorts, segment transitions and the
 * results of each journey against its control group.
 *
 * Runs nightly (analytics:refresh, after the insights recalculation) and on
 * demand. Everything is recalculated from the source tables in one
 * transaction, so readers never see a half-built month. Months are calendar
 * months in the tenant's time zone, for the last 24 months.
 */
final class RefreshAnalytics
{
    public const MONTHS = 24;

    public const TRANSITION_MONTHS = 12;

    /** Message statuses of a reminder that actually left. */
    private const SENT = "('sent','delivered','replied')";

    public function __construct(private readonly TenantContext $context) {}

    /** @return array{months: int, cohorts: int, transitions: int, journey_results: int} */
    public function handle(): array
    {
        $tenant = $this->context->getOrFail();
        $settings = AnalyticsSettings::of($tenant);
        $params = [
            $tenant->getKey(), $tenant->timezone ?: 'UTC', $settings->inactiveDays, $settings->activeWindowDays,
            $settings->accuracyToleranceDays, $settings->attributionDays, now()->toIso8601String(), self::MONTHS - 1,
        ];

        return DB::transaction(function () use ($tenant, $params): array {
            foreach (['analytics_monthly_metrics', 'analytics_cohorts', 'analytics_segment_transitions', 'analytics_journey_results'] as $table) {
                DB::table($table)->where('tenant_id', $tenant->getKey())->delete();
            }

            $months = DB::affectingStatement($this->monthlySql(), [...$params, ...CycleSettings::of($tenant)->bindings()]);
            $cohorts = DB::affectingStatement($this->cohortSql(), $params);
            $transitions = DB::affectingStatement($this->transitionSql(), [...array_slice($params, 0, 7), self::TRANSITION_MONTHS - 1]);
            $journeys = DB::affectingStatement($this->journeySql(), $params);

            // The reminder funnel of each month is the treatment side of the journey results.
            DB::update(<<<'SQL'
UPDATE analytics_monthly_metrics m SET reminders_sent = r.units, reminders_delivered = r.delivered,
       reminders_replied = r.replied, reminders_converted = r.converted
FROM (SELECT month, sum(units) AS units, sum(delivered) AS delivered, sum(replied) AS replied, sum(converted) AS converted
      FROM analytics_journey_results WHERE tenant_id = ? AND "group" = 'treatment' GROUP BY month) r
WHERE m.tenant_id = ? AND m.month = r.month
SQL, [$tenant->getKey(), $tenant->getKey()]);

            return ['months' => $months, 'cohorts' => $cohorts, 'transitions' => $transitions, 'journey_results' => $journeys];
        });
    }

    /** Shared CTEs: parameters and the tenant's completed orders with their place in each customer's history. */
    private function ordersCte(): string
    {
        return <<<'SQL'
params AS (
  SELECT ?::bigint AS tenant_id, ?::text AS tz, ?::int AS inactive_days, ?::int AS active_days,
         ?::int AS tolerance_days, ?::int AS attribution_days, ?::timestamptz AS now_at, ?::int AS months_back
),
bounds AS (
  SELECT p.*, (date_trunc('month', p.now_at AT TIME ZONE p.tz) - make_interval(months => p.months_back))::date AS first_month,
         date_trunc('month', p.now_at AT TIME ZONE p.tz)::date AS last_month
  FROM params p
),
o AS (
  SELECT o.id, o.account_id, o.occurred_at, o.total,
         date_trunc('month', o.occurred_at AT TIME ZONE b.tz)::date AS month,
         lag(o.occurred_at) OVER (PARTITION BY o.account_id ORDER BY o.occurred_at, o.id) AS previous_at,
         row_number() OVER (PARTITION BY o.account_id ORDER BY o.occurred_at, o.id) AS n
  FROM orders o CROSS JOIN bounds b
  WHERE o.tenant_id = b.tenant_id AND o.status = 'completed' AND o.account_id IS NOT NULL AND o.occurred_at < b.now_at
)
SQL;
    }

    private function monthlySql(): string
    {
        $orders = $this->ordersCte();
        $sent = self::SENT;
        $productCycles = CycleSettings::productCyclesCte('(SELECT tenant_id FROM bounds)');

        return <<<SQL
INSERT INTO analytics_monthly_metrics (tenant_id, month, orders, revenue, active_customers, new_customers, returning_customers,
  customers_to_date, repeat_customers_to_date, repurchase_rate, avg_days_between_purchases, recurring_active_customers,
  recovered_accounts, recovered_after_reminder, estimate_evaluated, estimate_mae_days, estimate_within_tolerance, refreshed_at)
WITH {$orders},
firsts AS (
  SELECT account_id, min(occurred_at) FILTER (WHERE n = 1) AS first_at, min(occurred_at) FILTER (WHERE n = 2) AS second_at
  FROM o GROUP BY account_id
),
months AS (
  SELECT m::date AS month, least((m + interval '1 month') AT TIME ZONE b.tz, b.now_at) AS end_at
  FROM bounds b, generate_series(greatest((SELECT min(month) FROM o), b.first_month), b.last_month, interval '1 month') m
  WHERE EXISTS (SELECT 1 FROM o)
),
per_month AS (
  SELECT month, count(*) AS orders, sum(total) AS revenue, count(DISTINCT account_id) AS active,
         count(DISTINCT account_id) FILTER (WHERE n = 1) AS new_customers,
         avg(extract(epoch FROM occurred_at - previous_at) / 86400.0) FILTER (
           WHERE (occurred_at AT TIME ZONE b.tz)::date > (previous_at AT TIME ZONE b.tz)::date) AS avg_gap
  FROM o CROSS JOIN bounds b GROUP BY month
),
recovered AS (
  SELECT o.month, count(DISTINCT o.account_id) AS accounts,
         count(DISTINCT o.account_id) FILTER (WHERE EXISTS (
           SELECT 1 FROM communication_messages cm
           WHERE cm.tenant_id = b.tenant_id AND cm.account_id = o.account_id AND cm.status IN {$sent}
             AND cm.sent_at <= o.occurred_at AND cm.sent_at >= o.occurred_at - make_interval(days => b.attribution_days)
         )) AS after_reminder
  FROM o CROSS JOIN bounds b
  WHERE o.previous_at IS NOT NULL AND o.occurred_at - o.previous_at > make_interval(days => b.inactive_days)
  GROUP BY o.month
),
to_date AS (
  SELECT m.month, count(*) FILTER (WHERE f.first_at < m.end_at) AS customers, count(*) FILTER (WHERE f.second_at < m.end_at) AS repeaters
  FROM months m CROSS JOIN firsts f GROUP BY m.month
),
recurring AS (
  SELECT m.month, count(DISTINCT o.account_id) AS accounts
  FROM months m CROSS JOIN bounds b
  JOIN o ON o.occurred_at < m.end_at AND o.occurred_at >= m.end_at - make_interval(days => b.active_days)
  JOIN firsts f ON f.account_id = o.account_id AND f.second_at < m.end_at
  GROUP BY m.month
),
{$productCycles},
product_purchases AS (
  SELECT DISTINCT o.account_id, i.product_id, o.month, (o.occurred_at AT TIME ZONE b.tz)::date AS purchase_day
  FROM o CROSS JOIN bounds b
  JOIN order_items i ON i.tenant_id = b.tenant_id AND i.order_id = o.id
  WHERE i.product_id IS NOT NULL
),
gaps AS (
  SELECT *, purchase_day - lag(purchase_day) OVER (PARTITION BY account_id, product_id ORDER BY purchase_day) AS gap_days
  FROM product_purchases
),
intervals AS (
  SELECT g.*, c.cycle_days, c.minimum_days
  FROM gaps g JOIN product_cycles c ON c.product_id = g.product_id WHERE g.gap_days IS NOT NULL
),
predictions AS (
  SELECT *, count(*) OVER w AS prior_intervals, avg(gap_days) OVER w AS historical_mean
  FROM intervals WINDOW w AS (PARTITION BY account_id, product_id ORDER BY purchase_day ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING)
),
accuracy AS (
  SELECT e.month, count(*) AS evaluated, avg(e.error_days) AS mae,
         100.0 * count(*) FILTER (WHERE e.error_days <= b.tolerance_days) / count(*) AS within
  FROM (
    SELECT month, abs(gap_days - CASE WHEN prior_intervals >= 2 AND historical_mean >= minimum_days THEN historical_mean ELSE cycle_days END) AS error_days
    FROM predictions WHERE (prior_intervals >= 2 AND historical_mean >= minimum_days) OR cycle_days IS NOT NULL
  ) e CROSS JOIN bounds b
  GROUP BY e.month, b.tolerance_days
)
SELECT b.tenant_id, m.month, coalesce(pm.orders, 0), coalesce(pm.revenue, 0), coalesce(pm.active, 0), coalesce(pm.new_customers, 0),
       coalesce(pm.active - pm.new_customers, 0), td.customers, td.repeaters,
       CASE WHEN td.customers > 0 THEN round(100.0 * td.repeaters / td.customers, 2) END,
       round(pm.avg_gap::numeric, 2), coalesce(r.accounts, 0), coalesce(rc.accounts, 0), coalesce(rc.after_reminder, 0),
       coalesce(a.evaluated, 0), round(a.mae::numeric, 2), round(a.within::numeric, 2), b.now_at
FROM months m CROSS JOIN bounds b
JOIN to_date td ON td.month = m.month
LEFT JOIN per_month pm ON pm.month = m.month
LEFT JOIN recurring r ON r.month = m.month
LEFT JOIN recovered rc ON rc.month = m.month
LEFT JOIN accuracy a ON a.month = m.month
SQL;
    }

    private function cohortSql(): string
    {
        $orders = $this->ordersCte();

        return <<<SQL
INSERT INTO analytics_cohorts (tenant_id, cohort_month, months_since, cohort_size, active_customers, orders, revenue, refreshed_at)
WITH {$orders},
firsts AS (SELECT account_id, month AS cohort_month FROM o WHERE n = 1),
sizes AS (SELECT cohort_month, count(*) AS size FROM firsts GROUP BY cohort_month)
SELECT b.tenant_id, f.cohort_month,
       ((date_part('year', o.month) - date_part('year', f.cohort_month)) * 12 + date_part('month', o.month) - date_part('month', f.cohort_month))::int AS months_since,
       s.size, count(DISTINCT o.account_id), count(*), sum(o.total), b.now_at
FROM o JOIN firsts f ON f.account_id = o.account_id
JOIN sizes s ON s.cohort_month = f.cohort_month
CROSS JOIN bounds b
WHERE f.cohort_month >= b.first_month
GROUP BY b.tenant_id, b.now_at, f.cohort_month, months_since, s.size
SQL;
    }

    /**
     * For each month, where the accounts that were in each segment at its start
     * were at its end. Segments can overlap, so an account counts once per pair;
     * an empty side (NULL) means "in no segment".
     */
    private function transitionSql(): string
    {
        return <<<'SQL'
INSERT INTO analytics_segment_transitions (tenant_id, month, from_segment_id, to_segment_id, accounts, refreshed_at)
WITH params AS (
  SELECT ?::bigint AS tenant_id, ?::text AS tz, ?::int AS inactive_days, ?::int AS active_days,
         ?::int AS tolerance_days, ?::int AS attribution_days, ?::timestamptz AS now_at, ?::int AS months_back
),
months AS (
  SELECT m::date AS month, m AT TIME ZONE p.tz AS start_at, least((m + interval '1 month') AT TIME ZONE p.tz, p.now_at) AS end_at
  FROM params p, generate_series(date_trunc('month', p.now_at AT TIME ZONE p.tz) - make_interval(months => p.months_back),
                                 date_trunc('month', p.now_at AT TIME ZONE p.tz), interval '1 month') m
),
s AS (
  SELECT sm.account_id, sm.segment_id, sm.entered_at, sm.exited_at
  FROM segment_memberships sm CROSS JOIN params p WHERE sm.tenant_id = p.tenant_id
),
at_start AS (
  SELECT m.month, s.account_id, s.segment_id FROM months m
  JOIN s ON s.entered_at < m.start_at AND (s.exited_at IS NULL OR s.exited_at >= m.start_at)
),
at_end AS (
  SELECT m.month, s.account_id, s.segment_id FROM months m
  JOIN s ON s.entered_at < m.end_at AND (s.exited_at IS NULL OR s.exited_at >= m.end_at)
),
accounts AS (SELECT month, account_id FROM at_start UNION SELECT month, account_id FROM at_end),
from_side AS (SELECT a.month, a.account_id, st.segment_id FROM accounts a LEFT JOIN at_start st ON st.month = a.month AND st.account_id = a.account_id),
to_side AS (SELECT a.month, a.account_id, en.segment_id FROM accounts a LEFT JOIN at_end en ON en.month = a.month AND en.account_id = a.account_id)
SELECT p.tenant_id, f.month, f.segment_id, t.segment_id, count(DISTINCT f.account_id), p.now_at
FROM from_side f JOIN to_side t ON t.month = f.month AND t.account_id = f.account_id
CROSS JOIN params p
GROUP BY p.tenant_id, p.now_at, f.month, f.segment_id, t.segment_id
SQL;
    }

    /**
     * Each reminder (journey × account × product × anchoring purchase) is one
     * unit: "treatment" when at least one message left, "control" when the
     * account was held out. A unit converts when the account buys the product
     * (or a substitute) within the journey's conversion window after the date
     * the reminder was due; revenue is everything the account bought in that window.
     */
    private function journeySql(): string
    {
        $orders = $this->ordersCte();
        $sent = self::SENT;
        $reason = Holdout::REASON;
        $window = Holdout::DEFAULT_CONVERSION_WINDOW_DAYS;

        return <<<SQL
INSERT INTO analytics_journey_results (tenant_id, month, journey_id, "group", units, delivered, replied, converted, revenue, refreshed_at)
WITH {$orders},
units AS (
  SELECT cm.journey_id, cm.account_id, cm.product_id, cm.anchor_order_at, min(cm.scheduled_at) AS due_at,
         bool_or(cm.status IN {$sent}) AS sent,
         bool_or(cm.status IN ('delivered','replied')) AS delivered,
         bool_or(cm.status = 'replied') AS replied,
         bool_or(cm.status = 'suppressed' AND cm.suppression_reason = '{$reason}') AS held_out
  FROM communication_messages cm CROSS JOIN bounds b
  WHERE cm.tenant_id = b.tenant_id AND cm.journey_id IS NOT NULL
  GROUP BY cm.journey_id, cm.account_id, cm.product_id, cm.anchor_order_at
),
classified AS (
  SELECT u.*, CASE WHEN u.sent THEN 'treatment' WHEN u.held_out THEN 'control' END AS grp,
         date_trunc('month', u.due_at AT TIME ZONE b.tz)::date AS month,
         make_interval(days => least(90, greatest(1, coalesce((j.settings->>'conversion_window_days')::int, {$window})))) AS window_length,
         p.substitute_group
  FROM units u CROSS JOIN bounds b
  JOIN communication_journeys j ON j.tenant_id = b.tenant_id AND j.id = u.journey_id
  LEFT JOIN products p ON p.tenant_id = b.tenant_id AND p.id = u.product_id
),
outcomes AS (
  -- Correlated lookups on the base tables (indexed by tenant, account and date), not on the CTE.
  SELECT c.*,
         EXISTS (
           SELECT 1 FROM orders co
           JOIN order_items i ON i.tenant_id = co.tenant_id AND i.order_id = co.id
           LEFT JOIN products ip ON ip.tenant_id = i.tenant_id AND ip.id = i.product_id
           WHERE co.tenant_id = b.tenant_id AND co.account_id = c.account_id AND co.status = 'completed'
             AND co.occurred_at > c.due_at AND co.occurred_at <= c.due_at + c.window_length AND co.occurred_at < b.now_at
             AND (c.product_id IS NULL OR i.product_id = c.product_id OR (c.substitute_group IS NOT NULL AND ip.substitute_group = c.substitute_group))
         ) AS converted,
         (SELECT coalesce(sum(co.total), 0) FROM orders co
          WHERE co.tenant_id = b.tenant_id AND co.account_id = c.account_id AND co.status = 'completed'
            AND co.occurred_at > c.due_at AND co.occurred_at <= c.due_at + c.window_length AND co.occurred_at < b.now_at) AS revenue
  FROM classified c CROSS JOIN bounds b
  WHERE c.grp IS NOT NULL AND c.month >= b.first_month
)
SELECT b.tenant_id, x.month, x.journey_id, x.grp, count(*), count(*) FILTER (WHERE x.delivered), count(*) FILTER (WHERE x.replied),
       count(*) FILTER (WHERE x.converted), sum(x.revenue), b.now_at
FROM outcomes x CROSS JOIN bounds b
GROUP BY b.tenant_id, b.now_at, x.month, x.journey_id, x.grp
SQL;
    }
}
