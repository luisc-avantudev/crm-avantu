<?php

namespace App\Domain\Insights\Support;

use App\Domain\Tenancy\Models\Tenant;

/**
 * Default purchase cycles per product category and the shortest average the
 * system believes (tenants.settings.purchase_cycles). See docs/ciclos-de-recompra.md.
 *
 * A category is its full path ("ALIMENTOS > ALIMENTO SECO"), as the ERP sends
 * it; a rule also covers its subcategories unless they have their own value.
 * An average below the minimum is discarded: 0 means no minimum.
 *
 * @phpstan-type CategoryCycle array{path: string, cycle_days: int|null, reminder_days: int|null, minimum_days: int|null}
 */
final readonly class CycleSettings
{
    public const SECTION = 'purchase_cycles';

    public const SEPARATOR = ' > ';

    public const MAX_DAYS = 3650;

    public const MAX_CATEGORIES = 1000;

    /** @param list<CategoryCycle> $categories */
    public function __construct(
        public int $minimumDays = 0,
        public array $categories = [],
    ) {}

    public static function of(Tenant $tenant): self
    {
        $stored = $tenant->settings[self::SECTION] ?? [];

        return self::fromArray(is_array($stored) ? $stored : []);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $categories = [];
        foreach (is_array($data['categories'] ?? null) ? $data['categories'] : [] as $row) {
            $path = is_array($row) && is_string($row['path'] ?? null) ? trim($row['path']) : '';
            if ($path === '') {
                continue;
            }
            $rule = [
                'path' => $path,
                'cycle_days' => self::days($row['cycle_days'] ?? null, 1),
                'reminder_days' => self::days($row['reminder_days'] ?? null, 0),
                'minimum_days' => self::days($row['minimum_days'] ?? null, 0),
            ];
            if ($rule['cycle_days'] !== null || $rule['reminder_days'] !== null || $rule['minimum_days'] !== null) {
                $categories[mb_strtolower($path)] = $rule;
            }
        }

        return new self(self::days($data['minimum_days'] ?? null, 0) ?? 0, array_values($categories));
    }

    /** @return array{minimum_days: int, categories: list<CategoryCycle>} */
    public function toArray(): array
    {
        return ['minimum_days' => $this->minimumDays, 'categories' => $this->categories];
    }

    /**
     * SQL of the CTE `product_cycles` (product_id, product_cycle_days,
     * cycle_days, reminder_days, minimum_days): what applies to each product
     * of a tenant. Each value comes from the product itself, else from its
     * closest category that has it. $tenant is a trusted SQL expression; the
     * bindings are the ones of `bindings()`, in place.
     */
    public static function productCyclesCte(string $tenant): string
    {
        return <<<SQL
category_rules AS MATERIALIZED (
    SELECT lower(path) AS path, cycle_days, reminder_days, minimum_days
    FROM jsonb_to_recordset(?::jsonb) AS rules(path text, cycle_days integer, reminder_days integer, minimum_days integer)
),
product_cycles AS (
    SELECT p.id AS product_id, p.cycle_days AS product_cycle_days,
           COALESCE(p.cycle_days, rule.cycle_days) AS cycle_days,
           COALESCE(p.reminder_days, rule.reminder_days) AS reminder_days,
           COALESCE(rule.minimum_days, ?::integer) AS minimum_days
    FROM products p
    CROSS JOIN LATERAL (
        SELECT (array_agg(r.cycle_days ORDER BY length(r.path) DESC) FILTER (WHERE r.cycle_days IS NOT NULL))[1] AS cycle_days,
               (array_agg(r.reminder_days ORDER BY length(r.path) DESC) FILTER (WHERE r.reminder_days IS NOT NULL))[1] AS reminder_days,
               (array_agg(r.minimum_days ORDER BY length(r.path) DESC) FILTER (WHERE r.minimum_days IS NOT NULL))[1] AS minimum_days
        FROM category_rules r
        CROSS JOIN LATERAL (SELECT lower(COALESCE(NULLIF(p.attributes->>'category_path', ''), p.category)) AS path) product
        WHERE product.path = r.path OR starts_with(product.path, r.path || ' > ')
    ) rule
    WHERE p.tenant_id = {$tenant}
)
SQL;
    }

    /** @return array{string, int} */
    public function bindings(): array
    {
        return [json_encode($this->categories, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $this->minimumDays];
    }

    private static function days(mixed $value, int $minimum): ?int
    {
        return is_numeric($value) ? max($minimum, min(self::MAX_DAYS, (int) $value)) : null;
    }
}
