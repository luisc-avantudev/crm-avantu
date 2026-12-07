<?php

/*
|--------------------------------------------------------------------------
| Exit criterion of phase 1
|--------------------------------------------------------------------------
|
| Every attempt to read or write another tenant's data fails, through the
| Eloquent global scope (first layer) and with the scope removed, through
| raw SQL, where only RLS stands (second layer). README section 6.
|
*/

use App\Domain\Audit\Models\Activity;
use App\Domain\Identity\Models\Role;
use App\Domain\Tenancy\Exceptions\MissingTenantContext;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolationProbe;

beforeEach(function () {
    IsolationProbe::ensureTable();

    $this->a = createTenant(['slug' => 'tenant-a']);
    $this->b = createTenant(['slug' => 'tenant-b']);

    $this->probeA = asTenant($this->a, fn () => IsolationProbe::query()->create(['name' => 'A']));
    $this->probeB = asTenant($this->b, fn () => IsolationProbe::query()->create(['name' => 'B']));
});

describe('reads', function () {
    it('only sees its own rows through the model', function () {
        asTenant($this->a, function () {
            expect(IsolationProbe::query()->pluck('name')->all())->toBe(['A'])
                ->and(IsolationProbe::query()->find($this->probeB->id))->toBeNull();
        });
    });

    it('only sees its own rows without the global scope (RLS)', function () {
        asTenant($this->a, function () {
            expect(IsolationProbe::query()->withoutGlobalScopes()->pluck('name')->all())->toBe(['A'])
                ->and(IsolationProbe::query()->withoutGlobalScopes()->whereKey($this->probeB->id)->exists())->toBeFalse();
        });
    });

    it('only sees its own rows with raw SQL (RLS)', function () {
        asTenant($this->a, function () {
            expect(DB::table('isolation_probes')->pluck('name')->all())->toBe(['A'])
                ->and(DB::select('SELECT * FROM isolation_probes WHERE tenant_id = ?', [$this->b->id]))->toBe([]);
        });
    });

    it('sees nothing without a tenant context', function () {
        expect(app(TenantContext::class)->check())->toBeFalse()
            ->and(IsolationProbe::query()->count())->toBe(0)
            ->and(IsolationProbe::query()->withoutGlobalScopes()->count())->toBe(0)
            ->and(DB::table('isolation_probes')->count())->toBe(0);
    });
});

describe('writes', function () {
    it('cannot insert a row for another tenant through the model', function () {
        asTenant($this->a, fn () => IsolationProbe::query()->create(['name' => 'x', 'tenant_id' => $this->b->id]));
    })->throws(MissingTenantContext::class);

    it('cannot insert a row for another tenant with raw SQL (RLS)', function () {
        asTenant($this->a, fn () => DB::table('isolation_probes')->insert([
            'tenant_id' => $this->b->id, 'name' => 'x', 'created_at' => now(), 'updated_at' => now(),
        ]));
    })->throws(QueryException::class, 'row-level security');

    it('cannot create tenant data without a context', function () {
        IsolationProbe::query()->create(['name' => 'orphan']);
    })->throws(MissingTenantContext::class);

    it('cannot update another tenant\'s rows', function () {
        asTenant($this->a, function () {
            expect(IsolationProbe::query()->whereKey($this->probeB->id)->update(['name' => 'hacked']))->toBe(0)
                ->and(IsolationProbe::query()->withoutGlobalScopes()->whereKey($this->probeB->id)->update(['name' => 'hacked']))->toBe(0)
                ->and(DB::update('UPDATE isolation_probes SET name = ? WHERE id = ?', ['hacked', $this->probeB->id]))->toBe(0);
        });

        expect(asTenant($this->b, fn () => $this->probeB->fresh()?->name))->toBe('B');
    });

    it('cannot move its own row to another tenant (RLS WITH CHECK)', function () {
        asTenant($this->a, fn () => DB::update('UPDATE isolation_probes SET tenant_id = ? WHERE id = ?', [$this->b->id, $this->probeA->id]));
    })->throws(QueryException::class, 'row-level security');

    it('cannot delete another tenant\'s rows', function () {
        asTenant($this->a, function () {
            expect(IsolationProbe::query()->withoutGlobalScopes()->whereKey($this->probeB->id)->delete())->toBe(0)
                ->and(DB::delete('DELETE FROM isolation_probes WHERE tenant_id = ?', [$this->b->id]))->toBe(0);
        });

        expect(asTenant($this->b, fn () => IsolationProbe::query()->count()))->toBe(1);
    });
});

describe('platform tables under RLS', function () {
    it('isolates roles, role assignments and role permissions', function () {
        asTenant($this->a, function () {
            expect(Role::query()->withoutGlobalScopes()->pluck('tenant_id')->unique()->all())->toBe([$this->a->id])
                ->and(DB::table('model_has_roles')->pluck('tenant_id')->unique()->all())->toBe([$this->a->id])
                ->and(DB::table('role_has_permissions')->whereNotIn('role_id', Role::query()->pluck('id'))->count())->toBe(0);
        });

        $rolesOfB = asTenant($this->b, fn () => Role::query()->pluck('id'));

        asTenant($this->a, function () use ($rolesOfB) {
            expect(DB::table('role_has_permissions')->whereIn('role_id', $rolesOfB)->count())->toBe(0)
                ->and(fn () => DB::table('model_has_roles')->insert([
                    'role_id' => $rolesOfB->first(), 'model_type' => 'user', 'model_id' => 1, 'tenant_id' => $this->b->id,
                ]))->toThrow(QueryException::class, 'row-level security');
        });
    });

    it('isolates the audit log and keeps platform entries apart', function () {
        asTenant($this->a, function () {
            expect(Activity::query()->withoutGlobalScopes()->pluck('tenant_id')->unique()->all())->toBe([$this->a->id]);
        });

        expect(Activity::query()->withoutGlobalScopes()->pluck('tenant_id')->unique()->all())->toBe([null])
            ->and(DB::table('activity_log')->whereNotNull('tenant_id')->count())->toBe(0);
    });
});

it('has RLS enabled and forced on every table with a tenant_id column', function () {
    $platformTables = ['tenant_user', 'api_keys', 'subscriptions', 'subscription_invoices']; // read before a tenant context exists or across tenants; see the tenants, integrations and SaaS migrations

    $tables = collect(DB::select(<<<'SQL'
        SELECT c.relname AS name, c.relrowsecurity AS enabled, c.relforcerowsecurity AS forced,
               EXISTS (SELECT 1 FROM pg_policies p WHERE p.tablename = c.relname AND p.policyname = 'tenant_isolation') AS has_policy
          FROM pg_class c
          JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
          JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id' AND NOT a.attisdropped
         WHERE c.relkind = 'r'
    SQL))->reject(fn ($table) => in_array($table->name, $platformTables, true));

    expect($tables)->not->toBeEmpty();

    foreach ($tables as $table) {
        expect([$table->name, $table->enabled, $table->forced, $table->has_policy])->toBe([$table->name, true, true, true]);
    }
});
