<?php

namespace App\Domain\Insights\Segments;

use App\Domain\Accounts\Models\FieldDefinition;

/**
 * Fields a segment rule can use: account columns, scores and the tenant's
 * active account custom fields (`custom_fields.<key>`).
 */
final class SegmentFields
{
    public const OPERATORS = ['=', '!=', '>', '>=', '<', '<=', 'contains', 'is_set', 'is_not_set'];

    /**
     * Built-in fields: SQL expression and whether it compares as a number.
     *
     * @var array<string, array{literal-string, bool}>
     */
    private const BASE = [
        'name' => ['accounts.name', false],
        'type' => ['accounts.type', false],
        'zone' => ['accounts.zone', false],
        'score.priority' => ['account_scores.priority', true],
        'score.churn_risk' => ['account_scores.churn_risk', true],
        'score.second_purchase_probability' => ['account_scores.second_purchase_probability', true],
        'score.promo_sensitivity' => ['account_scores.promo_sensitivity', true],
        'score.total_orders' => ['account_scores.total_orders', true],
        'score.average_order_value' => ['account_scores.average_order_value', true],
        'score.days_since_last_order' => ['floor(extract(epoch FROM (now() - account_scores.last_order_at)) / 86400)', true],
    ];

    /** @var array<string, string>|null custom field key => type */
    private ?array $custom = null;

    /** @return list<string> */
    public function keys(): array
    {
        return [...array_keys(self::BASE), ...array_map(fn (string $key) => 'custom_fields.'.$key, array_keys($this->custom()))];
    }

    public function exists(string $field): bool
    {
        return $this->expression($field) !== null;
    }

    /**
     * SQL expression for the field and whether it is numeric, or null when the field is unknown.
     * Custom field keys are bound as parameters, never interpolated.
     *
     * @return array{sql: literal-string, bindings: list<string>, numeric: bool}|null
     */
    public function expression(string $field): ?array
    {
        if (isset(self::BASE[$field])) {
            return ['sql' => self::BASE[$field][0], 'bindings' => [], 'numeric' => self::BASE[$field][1]];
        }
        if (preg_match('/^custom_fields\.([a-z][a-z0-9_]*)$/', $field, $match) !== 1 || ! isset($this->custom()[$match[1]])) {
            return null;
        }
        $numeric = $this->custom()[$match[1]] === 'number';

        return [
            'sql' => $numeric ? '(accounts.custom_fields ->> ?)::numeric' : 'accounts.custom_fields ->> ?',
            'bindings' => [$match[1]],
            'numeric' => $numeric,
        ];
    }

    /** @return array<string, string> */
    private function custom(): array
    {
        return $this->custom ??= FieldDefinition::query()
            ->where('entity_type', 'account')
            ->where('is_active', true)
            ->pluck('type', 'key')
            ->map(fn (mixed $type): string => (string) $type)
            ->all();
    }
}
