<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * RefreshDatabase that migrates with the schema owner (crm_owner).
 *
 * The application user (crm_app) cannot create tables, so `migrate:fresh`
 * runs on the `pgsql_migrations` connection, while each test still runs
 * inside a transaction on the default connection (crm_app).
 */
trait RefreshDatabaseAsOwner
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        return [
            '--database' => 'pgsql_migrations',
            '--drop-views' => $this->shouldDropViews(),
            '--drop-types' => $this->shouldDropTypes(),
            '--seed' => $this->shouldSeed(),
        ];
    }
}
