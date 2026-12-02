<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| The application must connect with a role that is neither superuser nor
| allowed to bypass RLS, and must not own the schema. Migrations use a
| separate owner role. See README, section 5 "Dos usuarios de base de datos".
*/

it('runs the application as crm_app without elevated privileges', function () {
    $role = DB::selectOne(
        'SELECT rolname, rolsuper, rolbypassrls, rolcreatedb, rolcreaterole
           FROM pg_roles WHERE rolname = current_user'
    );

    expect($role->rolname)->toBe('crm_app')
        ->and($role->rolsuper)->toBeFalse()
        ->and($role->rolbypassrls)->toBeFalse()
        ->and($role->rolcreatedb)->toBeFalse()
        ->and($role->rolcreaterole)->toBeFalse();
});

it('runs migrations as crm_owner, who owns the tables', function () {
    expect(DB::connection('pgsql_migrations')->selectOne('SELECT current_user AS name')->name)
        ->toBe('crm_owner');

    $owner = DB::selectOne("SELECT tableowner FROM pg_tables WHERE schemaname = 'public' AND tablename = 'users'");

    expect($owner->tableowner)->toBe('crm_owner');
});

it('lets crm_app read and write the migrated tables', function () {
    $user = User::factory()->create();

    expect(User::query()->find($user->id))->not->toBeNull();
});

it('does not let crm_app create tables', function () {
    DB::statement('CREATE TABLE should_not_exist (id bigint)');
})->throws(QueryException::class, 'permission denied');

it('enforces row level security for crm_app', function () {
    $owner = DB::connection('pgsql_migrations');

    $owner->statement('DROP TABLE IF EXISTS rls_probe');
    $owner->statement('CREATE TABLE rls_probe (id bigserial PRIMARY KEY, tenant_id bigint NOT NULL)');
    $owner->statement('ALTER TABLE rls_probe ENABLE ROW LEVEL SECURITY');
    $owner->statement('ALTER TABLE rls_probe FORCE ROW LEVEL SECURITY');
    $owner->statement("CREATE POLICY tenant_isolation ON rls_probe
        USING (tenant_id = current_setting('app.tenant_id', true)::bigint)
        WITH CHECK (tenant_id = current_setting('app.tenant_id', true)::bigint)");
    $owner->statement('GRANT SELECT, INSERT ON rls_probe TO crm_app');
    $owner->statement('GRANT USAGE ON SEQUENCE rls_probe_id_seq TO crm_app');

    try {
        DB::statement("SELECT set_config('app.tenant_id', '1', true)");
        DB::table('rls_probe')->insert(['tenant_id' => 1]);

        DB::statement("SELECT set_config('app.tenant_id', '2', true)");
        DB::table('rls_probe')->insert(['tenant_id' => 2]);

        expect(DB::table('rls_probe')->pluck('tenant_id')->all())->toBe([2]);

        DB::statement("SELECT set_config('app.tenant_id', '1', true)");

        expect(DB::table('rls_probe')->pluck('tenant_id')->all())->toBe([1])
            ->and(fn () => DB::table('rls_probe')->insert(['tenant_id' => 2]))
            ->toThrow(QueryException::class, 'row-level security');
    } finally {
        DB::rollBack(0);
        $owner->statement('DROP TABLE IF EXISTS rls_probe');
    }
});
