<?php

namespace App\Domain\Accounts\Support;

use Illuminate\Validation\ValidationException;

/**
 * Checks the fields of a custom object: select fields have options and every
 * formula points at fields of the same object, without cycles. Used by the
 * custom objects screen and by industry packs.
 */
final class FormulaGraph
{
    /** @param list<array<string, mixed>> $fields */
    public static function validate(array $fields): void
    {
        $fieldByKey = [];
        foreach ($fields as $field) {
            $fieldByKey[$field['key']] = $field;
        }
        $keys = array_fill_keys(array_keys($fieldByKey), true);
        $graph = [];
        foreach ($fields as $field) {
            if (($field['type'] ?? null) === 'select' && empty($field['options'])) {
                throw ValidationException::withMessages(['fields' => 'Los campos de lista requieren al menos una opción.']);
            }
            if (($field['type'] ?? null) !== 'calculated') {
                continue;
            }
            $formula = $field['formula'] ?? [];
            $op = $formula['op'] ?? '';
            $sources = match ($op) {
                'sum' => $formula['fields'] ?? [],
                'subtract', 'multiply', 'divide' => [$formula['left'] ?? '', $formula['right'] ?? ''],
                'days_between' => [$formula['from'] ?? '', $formula['to'] ?? ''],
                'days_since' => [$formula['field'] ?? ''],
                'age_stage' => array_values(array_filter([$formula['field'] ?? '', $formula['by'] ?? ''])),
                'add_days' => array_filter([$formula['date'] ?? '', $formula['days_field'] ?? '']),
                default => [],
            };
            if ($sources === [] || count(array_filter($sources, 'is_string')) !== count($sources) || array_diff($sources, array_keys($keys)) !== []) {
                throw ValidationException::withMessages(['fields' => 'Cada fórmula debe referirse a campos existentes del mismo objeto.']);
            }
            if ($op === 'age_stage' && (! is_array($formula['stages'] ?? null) || $formula['stages'] === [])) {
                throw ValidationException::withMessages(['fields' => 'La etapa por edad necesita al menos un grupo de etapas.']);
            }
            if (in_array($field['key'], $sources, true)) {
                throw ValidationException::withMessages(['fields' => 'Un campo calculado no puede depender de sí mismo.']);
            }
            $graph[$field['key']] = array_values(array_filter($sources, fn (string $key) => ($fieldByKey[$key]['type'] ?? null) === 'calculated'));
        }

        $visited = [];
        $visiting = [];
        $visit = function (string $key) use (&$visit, &$visited, &$visiting, $graph): void {
            if (isset($visiting[$key])) {
                throw ValidationException::withMessages(['fields' => 'Las fórmulas contienen una dependencia circular.']);
            }
            if (isset($visited[$key])) {
                return;
            }
            $visiting[$key] = true;
            foreach ($graph[$key] ?? [] as $dependency) {
                $visit($dependency);
            }
            unset($visiting[$key]);
            $visited[$key] = true;
        };
        foreach (array_keys($graph) as $key) {
            $visit($key);
        }
    }
}
