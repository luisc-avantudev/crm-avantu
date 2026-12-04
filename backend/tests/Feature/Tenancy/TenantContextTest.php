<?php

use App\Domain\Tenancy\Exceptions\MissingTenantContext;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;
use Tests\Support\IsolationProbe;
use Tests\Support\RecordsTenantJob;

beforeEach(function () {
    IsolationProbe::ensureTable();
    RecordsTenantJob::$seen = [];

    $this->a = createTenant(['slug' => 'tenant-a']);
    $this->b = createTenant(['slug' => 'tenant-b']);
});

it('sets app.tenant_id on the connection and clears it', function () {
    $setting = fn () => DB::selectOne("SELECT current_setting('app.tenant_id', true) AS v")->v;

    asTenant($this->a, fn () => expect($setting())->toBe((string) $this->a->id));

    expect($setting())->toBe('');
});

it('restores the previous tenant after run()', function () {
    $context = app(TenantContext::class);

    asTenant($this->a, function () use ($context) {
        asTenant($this->b, fn () => expect($context->id())->toBe($this->b->id));

        expect($context->id())->toBe($this->a->id);
    });

    expect($context->check())->toBeFalse();
});

describe('cache', function () {
    it('prefixes keys with the tenant', function () {
        asTenant($this->a, fn () => Cache::store('tenant')->put('greeting', 'hola A', 60));
        asTenant($this->b, fn () => Cache::store('tenant')->put('greeting', 'hola B', 60));

        expect(asTenant($this->a, fn () => Cache::store('tenant')->get('greeting')))->toBe('hola A')
            ->and(asTenant($this->b, fn () => Cache::store('tenant')->get('greeting')))->toBe('hola B')
            ->and(Cache::get("t:{$this->a->id}:greeting"))->toBe('hola A');
    });

    it('refuses to work without a tenant', function () {
        Cache::store('tenant')->get('greeting');
    })->throws(MissingTenantContext::class);
});

describe('files', function () {
    it('stores each tenant\'s files under its own folder', function () {
        $root = storage_path('framework/testing/disks/tenant-files');
        config(['filesystems.disks.tenant-files' => ['driver' => 'local', 'root' => $root], 'filesystems.disks.tenant.disk' => 'tenant-files']);

        asTenant($this->a, fn () => Storage::disk('tenant')->put('docs/contract.txt', 'A'));

        expect(file_get_contents("{$root}/{$this->a->id}/docs/contract.txt"))->toBe('A');

        expect(asTenant($this->b, fn () => Storage::disk('tenant')->exists('docs/contract.txt')))->toBeFalse();

        (new Filesystem)->deleteDirectory($root);
    });

    it('refuses to work without a tenant', function () {
        Storage::disk('tenant')->put('x.txt', 'x');
    })->throws(MissingTenantContext::class);
});

describe('queued jobs', function () {
    it('run with the tenant that dispatched them (sync queue)', function () {
        asTenant($this->a, function () {
            RecordsTenantJob::dispatch();

            expect(app(TenantContext::class)->id())->toBe($this->a->id);
        });

        expect(RecordsTenantJob::$seen)->toBe([$this->a->id])
            ->and(app(TenantContext::class)->check())->toBeFalse();
    });

    it('carry the tenant through a real queue to the worker', function () {
        config(['queue.connections.database.after_commit' => false]);

        // Statement closures: a PendingDispatch returned from the callback would
        // only be dispatched when destroyed, after the context is restored.
        asTenant($this->a, function () {
            RecordsTenantJob::dispatch()->onConnection('database');
        });
        asTenant($this->b, function () {
            RecordsTenantJob::dispatch()->onConnection('database');
        });

        expect(app(TenantContext::class)->check())->toBeFalse();

        // A high memory limit: the worker stops after any job once the test process passes it (128 MB by default).
        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--memory' => 2048]);

        expect(RecordsTenantJob::$seen)->toBe([$this->a->id, $this->b->id])
            ->and(app(TenantContext::class)->check())->toBeFalse()
            ->and(asTenant($this->a, fn () => IsolationProbe::query()->count()))->toBe(1)
            ->and(asTenant($this->b, fn () => IsolationProbe::query()->count()))->toBe(1);
    });
});

describe('commands and scheduler', function () {
    it('runs a command once per operational tenant', function () {
        $suspended = createTenant(['slug' => 'tenant-off', 'status' => 'suspended']);
        $seen = [];

        Artisan::command('test:record-tenant', function () use (&$seen) {
            $seen[] = app(TenantContext::class)->id();
        });

        $exit = Artisan::call('tenants:run', ['artisan_command' => 'test:record-tenant']);

        expect($exit)->toBe(0)
            ->and($seen)->toBe([$this->a->id, $this->b->id])
            ->and($seen)->not->toContain($suspended->id)
            ->and(app(TenantContext::class)->check())->toBeFalse();
    });

    it('can be limited to some tenants', function () {
        $seen = [];

        Artisan::command('test:record-tenant', function () use (&$seen) {
            $seen[] = app(TenantContext::class)->id();
        });

        Artisan::call('tenants:run', ['artisan_command' => 'test:record-tenant', '--tenant' => ['tenant-b']]);

        expect($seen)->toBe([$this->b->id]);
    });
});

describe('feature flags (Pennant)', function () {
    it('turns modules on by plan', function () {
        $growth = createTenant(['plan' => 'growth']);

        expect(asTenant($this->a, fn () => Feature::active('b2c')))->toBeFalse()
            ->and(asTenant($growth, fn () => Feature::active('b2c')))->toBeTrue()
            ->and(asTenant($growth, fn () => Feature::active('b2b')))->toBeFalse()
            ->and(Feature::active('b2c'))->toBeFalse();
    });

    it('lets a tenant override its plan', function () {
        $this->a->update(['features' => ['b2b' => true]]);

        expect(asTenant($this->a, fn () => Feature::active('b2b')))->toBeTrue()
            ->and(asTenant($this->b, fn () => Feature::active('b2b')))->toBeFalse();
    });
});
