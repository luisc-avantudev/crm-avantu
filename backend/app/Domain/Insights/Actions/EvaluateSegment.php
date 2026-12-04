<?php

namespace App\Domain\Insights\Actions;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\FieldDefinition;
use App\Domain\Insights\Models\Segment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EvaluateSegment
{
    /** @param list<int>|null $accountIds */
    public function handle(Segment $segment, ?array $accountIds = null): int
    {
        $rules = $segment->rules;
        $conditions = $rules['conditions'] ?? [];
        if (! in_array($rules['operator'] ?? 'and', ['and', 'or'], true) || ! is_array($conditions) || count($conditions) > 30) {
            throw ValidationException::withMessages(['rules' => 'Reglas inválidas.']);
        }
        $custom = FieldDefinition::query()->where('entity_type', 'account')->where('is_active', true)->pluck('type', 'key')->all();
        $columns = ['name' => 'accounts.name', 'type' => 'accounts.type', 'zone' => 'accounts.zone', 'score.priority' => 'account_scores.priority', 'score.churn_risk' => 'account_scores.churn_risk', 'score.second_purchase_probability' => 'account_scores.second_purchase_probability', 'score.promo_sensitivity' => 'account_scores.promo_sensitivity'];
        $query = Account::query()->leftJoin('account_scores', function ($join) {
            $join->on('account_scores.account_id', '=', 'accounts.id')->on('account_scores.tenant_id', '=', 'accounts.tenant_id');
        });
        if ($accountIds !== null) {
            $query->whereIn('accounts.id', array_map('intval', $accountIds));
        }
        if ($conditions) {
            $query->where(function (Builder $group) use ($conditions, $rules, $columns, $custom): void {
                foreach ($conditions as $condition) {
                    if (! is_array($condition)) {
                        throw ValidationException::withMessages(['rules' => 'Condición inválida.']);
                    }
                    $field = (string) ($condition['field'] ?? '');
                    $op = (string) ($condition['operator'] ?? '=');
                    $column = $columns[$field] ?? null;
                    if ($column === null && preg_match('/^custom_fields\.([a-z][a-z0-9_]*)$/', $field, $match) && isset($custom[$match[1]])) {
                        $column = $custom[$match[1]] === 'number' ? "(accounts.custom_fields->>'".$match[1]."')::numeric" : 'accounts.custom_fields->>'.$match[1];
                    }
                    if ($column === null || ! in_array($op, ['=', '!=', '>', '>=', '<', '<=', 'contains', 'is_set', 'is_not_set'], true)) {
                        throw ValidationException::withMessages(['rules' => 'Campo u operador no permitido.']);
                    }
                    $method = ($rules['operator'] ?? 'and') === 'or' ? 'orWhere' : 'where';
                    if ($op === 'is_set') {
                        $group->{$method}($column, '!=', '');
                    } elseif ($op === 'is_not_set') {
                        $group->{$method}(fn ($q) => $q->whereNull($column)->orWhere($column, ''));
                    } elseif ($op === 'contains') {
                        $group->{$method}($column, 'ilike', '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) ($condition['value'] ?? '')).'%');
                    } else {
                        $group->{$method}($column, $op, $condition['value'] ?? null);
                    }
                }
            });
        }
        $matches = $query->select('accounts.id')->distinct()->pluck('accounts.id')->map(fn ($id) => (int) $id)->all();
        $tenant = (int) $segment->tenant_id;
        $segmentId = (int) $segment->id;
        DB::transaction(function () use ($segment, $matches, $accountIds, $tenant, $segmentId): void {
            $current = DB::table('segment_memberships')->where('tenant_id', $tenant)->where('segment_id', $segmentId)->whereNull('exited_at');
            if ($accountIds !== null) {
                $current->whereIn('account_id', array_map('intval', $accountIds));
            }
            $existing = $current->pluck('account_id')->map(fn ($id) => (int) $id)->all();
            $now = now();
            $leaving = array_diff($existing, $matches);
            if ($leaving) {
                DB::table('segment_memberships')->where('tenant_id', $tenant)->where('segment_id', $segmentId)->whereNull('exited_at')->whereIn('account_id', $leaving)->update(['exited_at' => $now, 'updated_at' => $now]);
            }
            foreach (array_diff($matches, $existing) as $accountId) {
                DB::table('segment_memberships')->insert(['tenant_id' => $tenant, 'segment_id' => $segmentId, 'account_id' => $accountId, 'entered_at' => $now, 'snapshot' => json_encode(['rules' => $segment->rules]), 'created_at' => $now, 'updated_at' => $now]);
            }
            $segment->forceFill(['evaluated_at' => $now])->save();
        });

        return count($matches);
    }
}
