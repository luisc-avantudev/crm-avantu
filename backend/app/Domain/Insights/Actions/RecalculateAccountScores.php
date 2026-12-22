<?php

namespace App\Domain\Insights\Actions;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class RecalculateAccountScores
{
    /** @param list<int>|null $accountIds */
    public function handle(?array $accountIds = null): void
    {
        $tenant = app(TenantContext::class)->getOrFail();
        $tenantId = (int) $tenant->getKey();
        $ids = array_values(array_unique(array_map('intval', $accountIds ?? [])));
        if ($accountIds !== null && $ids === []) {
            return;
        }
        $filter = $accountIds === null ? '' : ' AND accounts.id IN ('.implode(',', $ids).')';
        $cycleFilter = $accountIds === null ? '' : ' AND account_id IN ('.implode(',', $ids).')';
        $settings = $tenant->settings ?? [];
        $rules = $settings['scoring_rules'] ?? [];
        $weights = $rules['priority_weights'] ?? ['churn_risk' => 0.5, 'second_purchase_probability' => 0.3, 'promo_sensitivity' => 0.2];
        $churnCycles = max(0.1, (float) ($rules['churn_risk_cycles'] ?? 1));
        $prior = max(0, min(100, (float) ($rules['second_purchase_prior'] ?? 0)));

        DB::statement(<<<'SQL'
WITH target_accounts AS (
    SELECT accounts.tenant_id, accounts.id AS account_id
    FROM accounts WHERE accounts.tenant_id = ?
SQL.$filter.<<<'SQL'
),
order_stats AS (
    SELECT orders.account_id, count(*)::integer AS total_orders,
           avg(orders.total)::numeric(14,2) AS average_order_value,
           max(orders.occurred_at) AS last_order_at,
           sum(orders.total)::numeric(14,2) AS total_spend
    FROM orders
    JOIN target_accounts ON target_accounts.account_id = orders.account_id
    WHERE orders.tenant_id = ? AND orders.status = 'completed'
    GROUP BY orders.account_id
),
repeat_rate AS (
    SELECT COALESCE(100.0 * count(*) FILTER (WHERE total_orders >= 2) / NULLIF(count(*), 0), ?::numeric) AS probability
    FROM order_stats
),
cycle_stats AS (
    SELECT account_id, avg(cycle_days)::numeric(10,2) AS average_cycle_days
           FROM account_product_cycles
    WHERE tenant_id = ? AND cycle_days IS NOT NULL
SQL.$cycleFilter.<<<'SQL'
    GROUP BY account_id
),
promotion_stats AS (
    SELECT orders.account_id,
           sum(order_items.discount) AS discount_amount,
           sum(order_items.list_price * order_items.quantity) AS list_amount
    FROM orders JOIN order_items ON order_items.tenant_id = orders.tenant_id AND order_items.order_id = orders.id
    JOIN target_accounts ON target_accounts.account_id = orders.account_id
    WHERE orders.tenant_id = ? AND orders.status = 'completed'
    GROUP BY orders.account_id
),
metrics AS (
    SELECT target_accounts.account_id,
           COALESCE(order_stats.total_orders, 0) AS total_orders,
           COALESCE(order_stats.average_order_value, 0) AS average_order_value,
           order_stats.last_order_at,
           COALESCE(cycle_stats.average_cycle_days, 0) AS average_cycle_days,
           CASE WHEN order_stats.last_order_at IS NULL OR COALESCE(cycle_stats.average_cycle_days, 0) <= 0 THEN 0
                ELSE LEAST(100, GREATEST(0, (((extract(epoch FROM (?::timestamptz - order_stats.last_order_at)) / 86400.0) / cycle_stats.average_cycle_days) - 1) * 100 / ?::numeric)) END AS churn_risk,
           CASE WHEN COALESCE(order_stats.total_orders, 0) = 0 THEN 0
                WHEN order_stats.total_orders = 1 THEN repeat_rate.probability
                ELSE 100 END AS second_purchase_probability,
           CASE WHEN COALESCE(promotion_stats.list_amount, 0) <= 0 THEN 0
                ELSE LEAST(100, GREATEST(0, 100 * promotion_stats.discount_amount / promotion_stats.list_amount)) END AS promo_sensitivity,
           COALESCE(repeat_rate.probability, 0) AS tenant_repeat_rate
    FROM target_accounts
    LEFT JOIN order_stats ON order_stats.account_id = target_accounts.account_id
    LEFT JOIN cycle_stats ON cycle_stats.account_id = target_accounts.account_id
    LEFT JOIN promotion_stats ON promotion_stats.account_id = target_accounts.account_id
    CROSS JOIN repeat_rate
),
scored AS (
    SELECT metrics.*,
           LEAST(100, GREATEST(0,
               metrics.churn_risk * ?::numeric + metrics.second_purchase_probability * ?::numeric + metrics.promo_sensitivity * ?::numeric
           )) AS priority
    FROM metrics
)
INSERT INTO account_scores (
    tenant_id, account_id, churn_risk, second_purchase_probability, promo_sensitivity,
    priority, total_orders, average_order_value, last_order_at, components, calculated_at, created_at, updated_at
)
SELECT ?, account_id, churn_risk, second_purchase_probability, promo_sensitivity, priority,
       total_orders, average_order_value, last_order_at,
       jsonb_build_object('average_cycle_days', average_cycle_days, 'tenant_repeat_rate', tenant_repeat_rate,
                          'churn_risk_cycles', ?::numeric, 'second_purchase_prior', ?::numeric), now(), now(), now()
FROM scored
ON CONFLICT (tenant_id, account_id) DO UPDATE SET
    churn_risk = EXCLUDED.churn_risk,
    second_purchase_probability = EXCLUDED.second_purchase_probability,
    promo_sensitivity = EXCLUDED.promo_sensitivity,
    priority = EXCLUDED.priority,
    total_orders = EXCLUDED.total_orders,
    average_order_value = EXCLUDED.average_order_value,
    last_order_at = EXCLUDED.last_order_at,
    components = EXCLUDED.components,
    calculated_at = now(),
    updated_at = now()
SQL, [$tenantId, $tenantId, $prior, $tenantId, $tenantId, now()->toIso8601String(), $churnCycles, (float) $weights['churn_risk'], (float) $weights['second_purchase_probability'], (float) $weights['promo_sensitivity'], $tenantId, $churnCycles, $prior]);
    }
}
