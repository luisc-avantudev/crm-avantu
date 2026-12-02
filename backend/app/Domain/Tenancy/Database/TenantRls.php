<?php

namespace App\Domain\Tenancy\Database;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Migration helper for Row Level Security, the second isolation layer.
 *
 *     use App\Domain\Tenancy\Database\TenantRls;
 *
 *     Schema::create('accounts', function (Blueprint $table) {
 *         $table->id();
 *         $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
 *         ...
 *     });
 *     TenantRls::enable('accounts');
 *
 * FORCE makes the policy apply to the table owner too, so even the
 * migrations user cannot read across tenants by accident.
 */
final class TenantRls
{
    public const POLICY = 'tenant_isolation';

    /**
     * SQL expression with the current tenant id, or NULL when none is set.
     */
    public static function currentTenant(): string
    {
        return "NULLIF(current_setting('".TenantContext::SETTING."', true), '')::bigint";
    }

    /**
     * Standard policy: rows are visible and writable only for their own tenant.
     */
    public static function enable(string $table, string $column = 'tenant_id'): void
    {
        $current = self::currentTenant();
        $column = self::identifier($column);

        self::enableWithPolicy($table, "{$column} = {$current}", "{$column} = {$current}");
    }

    /**
     * Policy for tables that also hold platform rows (tenant_id NULL), such as
     * the audit log: platform rows are only visible without a tenant context.
     */
    public static function enableNullable(string $table, string $column = 'tenant_id'): void
    {
        $current = self::currentTenant();
        $column = self::identifier($column);

        self::enableWithPolicy($table, "{$column} IS NOT DISTINCT FROM {$current}", "{$column} IS NOT DISTINCT FROM {$current}");
    }

    /**
     * Enable and force RLS with a custom policy (for tables without tenant_id
     * whose rows belong to a tenant through another table).
     */
    public static function enableWithPolicy(string $table, string $using, ?string $check = null): void
    {
        $table = self::identifier($table);
        $policy = self::POLICY;

        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        DB::statement("DROP POLICY IF EXISTS {$policy} ON {$table}");
        DB::statement("CREATE POLICY {$policy} ON {$table} USING ({$using}) WITH CHECK (".($check ?? $using).')');
    }

    public static function disable(string $table): void
    {
        $table = self::identifier($table);
        $policy = self::POLICY;

        DB::statement("DROP POLICY IF EXISTS {$policy} ON {$table}");
        DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
    }

    private static function identifier(string $name): string
    {
        if (preg_match('/^[a-z_][a-z0-9_]*$/', $name) !== 1) {
            throw new InvalidArgumentException("Invalid SQL identifier [{$name}].");
        }

        return $name;
    }
}
