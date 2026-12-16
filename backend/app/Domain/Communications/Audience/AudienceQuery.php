<?php

namespace App\Domain\Communications\Audience;

use App\Domain\Accounts\Models\Account;
use App\Domain\Insights\Segments\SegmentRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Turns audience filters into an account query. Row-level security keeps every
 * sub-query inside the current tenant; the joins also match on tenant_id.
 */
final class AudienceQuery
{
    /** @return Builder<Account> */
    public function accounts(AudienceFilters $filters): Builder
    {
        $query = Account::query()
            ->leftJoin('account_scores', function ($join): void {
                $join->on('account_scores.account_id', '=', 'accounts.id')->on('account_scores.tenant_id', '=', 'accounts.tenant_id');
            })
            ->select('accounts.*');

        foreach (QuickFilters::grouped($filters->quick) as $keys) {
            $query->where(function (Builder $group) use ($keys): void {
                foreach ($keys as $key) {
                    $group->orWhere(fn (Builder $one) => $this->quick($one, $key));
                }
            });
        }
        if ($filters->species !== []) {
            $query->where(fn (Builder $group) => $this->species($group, $filters->species));
        }
        if ($filters->lifeStages !== []) {
            $query->where(fn (Builder $group) => $this->lifeStages($group, $filters->lifeStages));
        }
        if ($filters->categories !== []) {
            $query->whereExists(fn (QueryBuilder $sub) => $this->bought($sub)->whereIn('products.category', $filters->categories));
        }
        if ($filters->brands !== []) {
            $query->whereExists(fn (QueryBuilder $sub) => $this->bought($sub)->whereIn('products.brand', $filters->brands));
        }
        if ($filters->segmentIds !== []) {
            $query->whereExists(fn (QueryBuilder $sub) => $sub->selectRaw('1')->from('segment_memberships')
                ->whereColumn('segment_memberships.account_id', 'accounts.id')
                ->whereColumn('segment_memberships.tenant_id', 'accounts.tenant_id')
                ->whereIn('segment_memberships.segment_id', $filters->segmentIds)
                ->whereNull('segment_memberships.exited_at'));
        }
        if ($filters->repurchaseWithinDays !== null) {
            $query->whereExists(fn (QueryBuilder $sub) => $this->cycles($sub)
                ->whereBetween('account_product_cycles.next_estimated_at', [now(), now()->addDays($filters->repurchaseWithinDays)]));
        }
        if ($filters->lastPurchaseFrom !== null) {
            $query->where('account_scores.last_order_at', '>=', $filters->lastPurchaseFrom.' 00:00:00');
        }
        if ($filters->lastPurchaseTo !== null) {
            $query->where('account_scores.last_order_at', '<=', $filters->lastPurchaseTo.' 23:59:59');
        }
        (new SegmentRules)->apply($query, $filters->rules);

        return $query;
    }

    /** @param Builder<Account> $query */
    private function quick(Builder $query, string $key): void
    {
        match ($key) {
            'dog_owners', 'cat_owners' => $this->species($query, [QuickFilters::SPECIES[$key]]),
            'puppies', 'seniors' => $this->lifeStages($query, [QuickFilters::LIFE_STAGES[$key]]),
            // The best ranked share of accounts with purchases, by priority and then by
            // second purchase probability; ties are broken by account so the size is exact.
            'top_probability' => $query->whereRaw(
                'accounts.id IN (SELECT ranked.account_id FROM (SELECT s.account_id, row_number() OVER (ORDER BY s.priority DESC, s.second_purchase_probability DESC, s.account_id) AS position, count(*) OVER () AS scored FROM account_scores s WHERE s.total_orders > 0) AS ranked WHERE ranked.position <= ceil(ranked.scored * ?::numeric))',
                [QuickFilters::TOP_SHARE],
            ),
            'repurchase_soon' => $query->whereExists(fn (QueryBuilder $sub) => $this->cycles($sub)
                ->whereBetween('account_product_cycles.next_estimated_at', [now(), now()->addDays(QuickFilters::REPURCHASE_SOON_DAYS)])),
            'repurchase_overdue' => $query->whereExists(fn (QueryBuilder $sub) => $this->cycles($sub)
                ->where('account_product_cycles.next_estimated_at', '<', now())),
            'churn_risk' => $query->where('account_scores.churn_risk', '>=', QuickFilters::CHURN_THRESHOLD),
            'inactive_60' => $query->where('account_scores.last_order_at', '<=', now()->subDays(QuickFilters::INACTIVE_DAYS)),
            'one_purchase' => $query->where('account_scores.total_orders', 1),
            default => null,
        };
    }

    /**
     * Owners of any of the species: the account's main species, a registered pet
     * of that species or a purchased product tagged with it (case-insensitive).
     *
     * @param  Builder<Account>  $query
     * @param  list<string>  $species
     */
    private function species(Builder $query, array $species): void
    {
        $lower = array_map(fn (string $value): string => mb_strtolower($value), $species);
        $query->where(function (Builder $any) use ($lower): void {
            foreach ($lower as $value) {
                $needle = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value).'%';
                $any->orWhereRaw("accounts.custom_fields ->> 'especie_principal' ILIKE ?", [$needle]);
            }
            $any->orWhereExists(fn (QueryBuilder $sub) => $this->records($sub)
                ->whereIn(DB::raw("lower(custom_records.data ->> 'especie')"), $lower));
            $any->orWhereExists(fn (QueryBuilder $sub) => $this->bought($sub)
                ->whereRaw("EXISTS (SELECT 1 FROM jsonb_array_elements_text(CASE WHEN jsonb_typeof(products.attributes -> 'species') = 'array' THEN products.attributes -> 'species' ELSE '[]'::jsonb END) AS tag WHERE lower(tag) = ANY (?::text[]))", [$this->pgArray($lower)]));
        });
    }

    /**
     * @param  Builder<Account>  $query
     * @param  list<string>  $stages
     */
    private function lifeStages(Builder $query, array $stages): void
    {
        $lower = array_map(fn (string $value): string => mb_strtolower($value), $stages);
        $query->whereExists(fn (QueryBuilder $sub) => $this->records($sub)
            ->whereIn(DB::raw("lower(custom_records.data ->> 'etapa_vida')"), $lower));
    }

    /** Lines of completed orders of the account, joined to their product. */
    private function bought(QueryBuilder $sub): QueryBuilder
    {
        return $sub->selectRaw('1')->from('orders')
            ->join('order_items', fn ($join) => $join->on('order_items.tenant_id', '=', 'orders.tenant_id')->on('order_items.order_id', '=', 'orders.id'))
            ->join('products', fn ($join) => $join->on('products.tenant_id', '=', 'order_items.tenant_id')->on('products.id', '=', 'order_items.product_id'))
            ->whereColumn('orders.account_id', 'accounts.id')
            ->whereColumn('orders.tenant_id', 'accounts.tenant_id')
            ->where('orders.status', 'completed');
    }

    private function records(QueryBuilder $sub): QueryBuilder
    {
        return $sub->selectRaw('1')->from('custom_records')
            ->whereColumn('custom_records.account_id', 'accounts.id')
            ->whereColumn('custom_records.tenant_id', 'accounts.tenant_id');
    }

    private function cycles(QueryBuilder $sub): QueryBuilder
    {
        return $sub->selectRaw('1')->from('account_product_cycles')
            ->whereColumn('account_product_cycles.account_id', 'accounts.id')
            ->whereColumn('account_product_cycles.tenant_id', 'accounts.tenant_id');
    }

    /** @param list<string> $values */
    private function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(fn (string $value): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"', $values)).'}';
    }
}
