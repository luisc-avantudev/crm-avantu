<?php

namespace App\Domain\Accounts\Actions;

use Carbon\CarbonImmutable;
use Throwable;

final class ResolveCalculatedFields
{
    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function handle(array $fields, array $values): array
    {
        $definitions = [];
        foreach ($fields as $field) {
            if (isset($field['key']) && ($field['type'] ?? null) === 'calculated') {
                $definitions[$field['key']] = $field['formula'] ?? [];
            }
        }

        foreach (array_keys($definitions) as $key) {
            $this->resolve($key, $definitions, $values, []);
        }

        return $values;
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @param  array<string, mixed>  $values
     * @param  list<string>  $stack
     */
    private function resolve(string $key, array $definitions, array &$values, array $stack): mixed
    {
        if (! isset($definitions[$key]) || in_array($key, $stack, true)) {
            return $values[$key] ?? null;
        }
        unset($values[$key]);
        $stack[] = $key;
        $formula = $definitions[$key];
        $get = function (string $source) use (&$values, $definitions, $stack): mixed {
            return isset($definitions[$source])
                ? $this->resolve($source, $definitions, $values, $stack)
                : ($values[$source] ?? null);
        };

        try {
            $values[$key] = match ($formula['op'] ?? '') {
                'sum' => $this->numbers($formula['fields'] ?? [], $get, static fn (array $numbers) => array_sum($numbers)),
                'subtract' => $this->binary($formula, $get, static fn (float $left, float $right) => $left - $right),
                'multiply' => $this->binary($formula, $get, static fn (float $left, float $right) => $left * $right),
                'divide' => $this->binary($formula, $get, static fn (float $left, float $right) => $right === 0.0 ? null : $left / $right),
                'days_between' => $this->daysBetween($get((string) ($formula['from'] ?? '')), $get((string) ($formula['to'] ?? ''))),
                'days_since' => $this->daysBetween($get((string) ($formula['field'] ?? '')), now()),
                'age_stage' => $this->ageStage($get((string) ($formula['field'] ?? '')), $get((string) ($formula['by'] ?? '')), $formula['stages'] ?? []),
                'add_days' => $this->addDays($get((string) ($formula['date'] ?? '')), (float) ($get((string) ($formula['days_field'] ?? '')) ?? $formula['days'] ?? 0)),
                default => null,
            };
        } catch (Throwable) {
            $values[$key] = null;
        }

        return $values[$key];
    }

    /**
     * @param  list<string>  $keys
     * @param  callable(string): mixed  $get
     * @param  callable(list<float>): mixed  $operation
     */
    private function numbers(array $keys, callable $get, callable $operation): mixed
    {
        $numbers = [];
        foreach ($keys as $key) {
            $value = $get($key);
            if (! is_numeric($value)) {
                return null;
            }
            $numbers[] = (float) $value;
        }

        return $operation($numbers);
    }

    /**
     * @param  array<string, mixed>  $formula
     * @param  callable(string): mixed  $get
     * @param  callable(float, float): mixed  $operation
     */
    private function binary(array $formula, callable $get, callable $operation): mixed
    {
        $left = $get((string) ($formula['left'] ?? ''));
        $right = $get((string) ($formula['right'] ?? ''));
        if (! is_numeric($left) || ! is_numeric($right)) {
            return null;
        }

        return $operation((float) $left, (float) $right);
    }

    private function daysBetween(mixed $from, mixed $to): ?int
    {
        if (! $from || ! $to) {
            return null;
        }

        return (int) CarbonImmutable::parse($from)->startOfDay()->diffInDays(CarbonImmutable::parse($to)->startOfDay(), false);
    }

    private function addDays(mixed $date, float $days): ?string
    {
        if (! $date) {
            return null;
        }

        return CarbonImmutable::parse($date)->addDays((int) $days)->toDateString();
    }

    /**
     * Stage of life from a birth date: the first stage whose `max_months` the
     * age has not reached yet (a stage without it closes the list). `stages`
     * is keyed by the value of the `by` field (e.g. the species), with `*` as
     * the fallback, so a cat and a dog of the same age can be in different stages.
     *
     * @param  mixed  $stages  array<string, list<array{label: string, max_months?: int|null}>>
     */
    private function ageStage(mixed $born, mixed $group, mixed $stages): ?string
    {
        if (! $born || ! is_array($stages)) {
            return null;
        }
        $bands = $stages[is_scalar($group) ? (string) $group : ''] ?? $stages['*'] ?? null;
        if (! is_array($bands)) {
            return null;
        }
        $months = (int) CarbonImmutable::parse($born)->startOfDay()->diffInMonths(CarbonImmutable::now()->startOfDay());
        foreach ($bands as $band) {
            $max = $band['max_months'] ?? null;
            if ($max === null || $months < (int) $max) {
                return isset($band['label']) ? (string) $band['label'] : null;
            }
        }

        return null;
    }
}
