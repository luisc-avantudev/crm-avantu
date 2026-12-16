<?php

namespace App\Domain\Insights\Segments;

use App\Domain\Accounts\Models\Account;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Applies segment rules ({operator: and|or, conditions: [{field, operator, value}]})
 * to an account query that already joins account_scores. Shared by segments and
 * campaign audiences.
 */
final class SegmentRules
{
    public const MAX_CONDITIONS = 30;

    private readonly SegmentFields $fields;

    public function __construct(?SegmentFields $fields = null)
    {
        $this->fields = $fields ?? new SegmentFields;
    }

    /**
     * @param  Builder<Account>  $query
     * @param  array{operator?: string, conditions?: list<array{field: string, operator: string, value?: string|null}>}  $rules
     */
    public function apply(Builder $query, array $rules): void
    {
        $operator = $rules['operator'] ?? 'and';
        $conditions = $rules['conditions'] ?? [];
        if (! in_array($operator, ['and', 'or'], true) || count($conditions) > self::MAX_CONDITIONS) {
            throw ValidationException::withMessages(['rules' => 'Reglas inválidas.']);
        }
        if ($conditions === []) {
            return;
        }
        $query->where(function (Builder $group) use ($conditions, $operator): void {
            foreach ($conditions as $condition) {
                $this->condition($group, $condition, $operator === 'or' ? 'or' : 'and');
            }
        });
    }

    /**
     * @param  Builder<Account>  $group
     * @param  array{field: string, operator: string, value?: string|null}  $condition
     */
    private function condition(Builder $group, array $condition, string $boolean): void
    {
        $expression = $this->fields->expression($condition['field']);
        $op = $condition['operator'];
        $comparison = match ($op) {
            '=' => '=', '!=' => '!=', '>' => '>', '>=' => '>=', '<' => '<', '<=' => '<=',
            'contains', 'is_set', 'is_not_set' => '',
            default => null,
        };
        if ($expression === null || $comparison === null) {
            throw ValidationException::withMessages(['rules' => 'Campo u operador no permitido.']);
        }
        ['sql' => $sql, 'bindings' => $bindings, 'numeric' => $numeric] = $expression;
        $value = $condition['value'] ?? null;

        if ($op === 'is_set') {
            $group->whereRaw($numeric ? "({$sql}) IS NOT NULL" : "NULLIF({$sql}, '') IS NOT NULL", $bindings, $boolean);

            return;
        }
        if ($op === 'is_not_set') {
            $group->whereRaw($numeric ? "({$sql}) IS NULL" : "NULLIF({$sql}, '') IS NULL", $bindings, $boolean);

            return;
        }
        if ($op === 'contains') {
            $needle = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], (string) $value).'%';
            $group->whereRaw("({$sql})::text ILIKE ?", [...$bindings, $needle], $boolean);

            return;
        }
        if ($numeric && ! is_numeric($value)) {
            throw ValidationException::withMessages(['rules' => 'El campo '.$condition['field'].' solo admite valores numéricos.']);
        }
        $group->whereRaw("({$sql}) {$comparison} ".($numeric ? '?::numeric' : '?'), [...$bindings, (string) $value], $boolean);
    }
}
