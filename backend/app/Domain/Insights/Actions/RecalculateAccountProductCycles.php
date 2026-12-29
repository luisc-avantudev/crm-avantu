<?php

namespace App\Domain\Insights\Actions;

use App\Domain\Insights\Support\CycleSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class RecalculateAccountProductCycles
{
    /**
     * Rebuild product-level intervals using PostgreSQL LAG() over completed orders.
     * Invoices of the same day (tenant's time zone) count as one purchase. The
     * account's average is used from three purchases on, unless it is below the
     * minimum; then, and with fewer purchases, the cycle of the product or of
     * its category (CycleSettings, docs/ciclos-de-recompra.md).
     *
     * @param  list<int>|null  $accountIds
     */
    public function handle(?array $accountIds = null): void
    {
        $tenant = app(TenantContext::class)->getOrFail();
        $tenantId = $tenant->getKey();
        $settings = CycleSettings::of($tenant);
        $timezone = $tenant->timezone ?: 'UTC';
        $ids = array_values(array_unique(array_map('intval', $accountIds ?? [])));
        if ($accountIds !== null && $ids === []) {
            return;
        }
        $filter = $accountIds === null ? '' : ' AND orders.account_id IN ('.implode(',', $ids).')';
        DB::transaction(function () use ($tenantId, $settings, $timezone, $ids, $accountIds, $filter): void {
            $delete = DB::table('account_product_cycles')->where('tenant_id', $tenantId);
            if ($accountIds !== null) {
                $delete->whereIn('account_id', $ids);
            }
            $delete->delete();

            $sql = 'WITH '.CycleSettings::productCyclesCte('?').<<<'SQL'
,
purchases AS (
    SELECT orders.tenant_id, orders.account_id, order_items.product_id,
           (orders.occurred_at AT TIME ZONE ?)::date AS purchase_day,
           max(orders.occurred_at) AS purchased_at,
           max(COALESCE(order_items.brand, products.brand)) AS brand,
           max(COALESCE(order_items.category, products.category)) AS category,
           max(COALESCE(order_items.presentation, products.presentation)) AS presentation,
           max(products.substitute_group) AS substitute_group
    FROM orders
    JOIN order_items ON order_items.tenant_id = orders.tenant_id AND order_items.order_id = orders.id
    JOIN products ON products.tenant_id = order_items.tenant_id AND products.id = order_items.product_id
    WHERE orders.tenant_id = ? AND orders.account_id IS NOT NULL AND orders.status = 'completed'
      AND order_items.product_id IS NOT NULL
SQL.$filter.<<<'SQL'
    GROUP BY orders.tenant_id, orders.account_id, order_items.product_id, purchase_day
),
lagged AS (
    SELECT purchases.*,
           purchase_day - lag(purchase_day) OVER (PARTITION BY account_id, product_id ORDER BY purchase_day) AS gap_days
    FROM purchases
),
summary AS (
    SELECT tenant_id, account_id, product_id, count(*)::integer AS purchase_count,
           avg(gap_days) AS average_days,
           stddev_samp(gap_days) AS standard_deviation_days,
           max(purchased_at) AS last_order_at,
           mode() WITHIN GROUP (ORDER BY brand) FILTER (WHERE brand IS NOT NULL) AS habitual_brand,
           mode() WITHIN GROUP (ORDER BY presentation) FILTER (WHERE presentation IS NOT NULL) AS habitual_presentation,
           max(substitute_group) AS substitute_group,
           count(DISTINCT brand) FILTER (WHERE brand IS NOT NULL) > 1 AS brand_changed,
           count(DISTINCT presentation) FILTER (WHERE presentation IS NOT NULL) > 1 AS presentation_changed
    FROM lagged
    GROUP BY tenant_id, account_id, product_id
),
judged AS (
    SELECT summary.*, product_cycles.product_cycle_days, product_cycles.cycle_days AS default_cycle_days,
           product_cycles.reminder_days AS default_reminder_days,
           summary.purchase_count >= 3 AS has_history,
           summary.purchase_count >= 3 AND summary.average_days < product_cycles.minimum_days AS average_discarded
    FROM summary JOIN product_cycles ON product_cycles.product_id = summary.product_id
),
calculated AS (
    SELECT judged.*,
           CASE WHEN has_history AND NOT average_discarded THEN greatest(1, round(average_days)::integer)
                ELSE default_cycle_days END AS effective_cycle_days,
           CASE WHEN has_history AND NOT average_discarded THEN 'history'
                WHEN product_cycle_days IS NULL AND default_cycle_days IS NOT NULL THEN 'category_default'
                ELSE 'product_default' END AS cycle_source
    FROM judged
)
INSERT INTO account_product_cycles (
    tenant_id, account_id, product_id, purchase_count, average_days, standard_deviation_days,
    pattern, average_discarded, cycle_source, cycle_days, reminder_days, last_order_at, next_estimated_at, reminder_at,
    habitual_brand, habitual_presentation, substitute_group, brand_changed, presentation_changed,
    substitute_changed, created_at, updated_at
)
SELECT tenant_id, account_id, product_id, purchase_count, average_days, standard_deviation_days,
       CASE WHEN NOT has_history OR average_discarded THEN 'insufficient_data'
            WHEN COALESCE(standard_deviation_days, 0) / NULLIF(average_days, 0) <= 0.25 THEN 'regular'
            ELSE 'irregular' END,
       average_discarded, cycle_source, effective_cycle_days, default_reminder_days, last_order_at,
       CASE WHEN effective_cycle_days IS NOT NULL THEN last_order_at + effective_cycle_days * interval '1 day' END,
       CASE WHEN effective_cycle_days IS NOT NULL THEN last_order_at + (effective_cycle_days - COALESCE(default_reminder_days, 0)) * interval '1 day' END,
       habitual_brand, habitual_presentation, substitute_group, brand_changed, presentation_changed, false, now(), now()
FROM calculated
ON CONFLICT (tenant_id, account_id, product_id) DO UPDATE SET
    purchase_count = EXCLUDED.purchase_count, average_days = EXCLUDED.average_days,
    standard_deviation_days = EXCLUDED.standard_deviation_days, pattern = EXCLUDED.pattern,
    average_discarded = EXCLUDED.average_discarded, cycle_source = EXCLUDED.cycle_source, cycle_days = EXCLUDED.cycle_days,
    reminder_days = EXCLUDED.reminder_days, last_order_at = EXCLUDED.last_order_at,
    next_estimated_at = EXCLUDED.next_estimated_at, reminder_at = EXCLUDED.reminder_at,
    habitual_brand = EXCLUDED.habitual_brand, habitual_presentation = EXCLUDED.habitual_presentation,
    substitute_group = EXCLUDED.substitute_group, brand_changed = EXCLUDED.brand_changed,
    presentation_changed = EXCLUDED.presentation_changed, updated_at = now()
SQL;
            DB::statement($sql, [...$settings->bindings(), $tenantId, $timezone, $tenantId]);

            $groupFilter = $accountIds === null ? '' : ' AND account_id IN ('.implode(',', $ids).')';
            DB::statement(<<<'SQL'
WITH ranked AS (
    SELECT account_id, substitute_group,
           (array_agg(product_id ORDER BY purchase_count DESC, last_order_at DESC))[1] AS habitual_product_id,
           (array_agg(product_id ORDER BY last_order_at DESC))[1] AS latest_product_id
    FROM account_product_cycles
    WHERE tenant_id = ? AND substitute_group IS NOT NULL
SQL.$groupFilter.<<<'SQL'
    GROUP BY account_id, substitute_group
)
UPDATE account_product_cycles AS cycles
SET substitute_changed = ranked.habitual_product_id <> ranked.latest_product_id, updated_at = now()
FROM ranked
WHERE cycles.tenant_id = ? AND cycles.account_id = ranked.account_id AND cycles.substitute_group = ranked.substitute_group
SQL, [$tenantId, $tenantId]);
        });
    }
}
