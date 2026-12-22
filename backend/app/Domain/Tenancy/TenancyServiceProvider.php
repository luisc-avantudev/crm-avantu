<?php

namespace App\Domain\Tenancy;

use App\Domain\IndustryPacks\IndustryPacks;
use App\Domain\Tenancy\Cache\TenantStore;
use App\Domain\Tenancy\Console\RunForTenantsCommand;
use App\Domain\Tenancy\CustomDomains\DnsLookup;
use App\Domain\Tenancy\CustomDomains\SystemDnsLookup;
use App\Domain\Tenancy\Events\TenantContextChanged;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Queue\RestoreTenantForJobs;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use Laravel\Pennant\Feature;
use Sentry\State\Scope;
use Spatie\Permission\PermissionRegistrar;

use function Sentry\configureScope;

/**
 * Wires the tenant context into the database (RLS), permissions, cache,
 * files, queues, feature flags, rate limits and error monitoring.
 */
class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantContext::class);
        $this->app->singleton(RestoreTenantForJobs::class);
        $this->app->singleton(Plans::class);
        $this->app->singleton(IndustryPacks::class);
        $this->app->bind(DnsLookup::class, SystemDnsLookup::class);
    }

    public function boot(): void
    {
        $this->bootDatabase();
        $this->bootContextListeners();
        $this->bootCacheAndFiles();
        $this->bootFeatures();
        $this->bootRateLimits();

        Gate::before(fn (User $user) => $user->is_superadmin ? true : null);

        $this->app->make(RestoreTenantForJobs::class)->register($this->app->make(Dispatcher::class));

        if ($this->app->runningInConsole()) {
            $this->commands([RunForTenantsCommand::class]);
        }
    }

    /**
     * A new or re-established connection gets the current tenant again, so
     * a reconnect can never run queries with a stale or missing setting.
     */
    private function bootDatabase(): void
    {
        Event::listen(function (ConnectionEstablished $event): void {
            $context = $this->app->make(TenantContext::class);

            if ($context->check() && $event->connectionName === config('database.default')) {
                $context->applyTo($event->connection);
            }
        });

        // A rollback also reverts set_config: write the current tenant back.
        Event::listen(function (TransactionRolledBack $event): void {
            if ($event->connectionName === config('database.default')) {
                $this->app->make(TenantContext::class)->applyTo($event->connection);
            }
        });
    }

    private function bootContextListeners(): void
    {
        $permissionCacheKey = (string) config('permission.cache.key');

        Event::listen(function (TenantContextChanged $event) use ($permissionCacheKey): void {
            $tenantId = $event->tenant?->getKey();

            // Roles live per tenant (and under RLS): keep one permission cache per tenant.
            config(['permission.cache.key' => $tenantId === null ? $permissionCacheKey : "{$permissionCacheKey}.t:{$tenantId}"]);
            $this->app->make(PermissionRegistrar::class)->initializeCache();

            Storage::forgetDisk('tenant');
            Feature::flushCache();

            if (function_exists('Sentry\configureScope')) {
                configureScope(fn (Scope $scope) => $scope->setTag('tenant', $event->tenant === null ? 'none' : $event->tenant->slug));
            }
        });
    }

    /**
     * Cache::store('tenant') and Storage::disk('tenant'): prefixed with the tenant.
     */
    private function bootCacheAndFiles(): void
    {
        Cache::extend('tenant', function (Application $app, array $config) {
            $inner = Cache::store($config['wraps'] ?? null)->getStore();

            return Cache::repository(new TenantStore($inner, $app->make(TenantContext::class)), $config);
        });

        Storage::extend('tenant', function (Application $app, array $config) {
            $tenantId = $app->make(TenantContext::class)->getOrFail('the tenant disk')->getKey();

            return $app->make('filesystem')->createScopedDriver([
                'disk' => $config['disk'],
                'prefix' => (string) $tenantId,
            ]);
        });
    }

    /**
     * Modules are Pennant features scoped to the current tenant:
     * Feature::active('b2c'). The value comes from the plan, unless the
     * tenant overrides it (tenants.features).
     */
    private function bootFeatures(): void
    {
        Feature::resolveScopeUsing(fn () => $this->app->make(TenantContext::class)->tenant());

        foreach ($this->app->make(Plans::class)->modules() as $module) {
            Feature::define($module, fn (?Tenant $tenant) => $tenant?->hasModule($module) ?? false);
        }
    }

    private function bootRateLimits(): void
    {
        // Applied after ResolveTenant: a shared budget per tenant (from its plan) and one per user.
        RateLimiter::for('tenant', function (Request $request) {
            $tenant = $this->app->make(TenantContext::class)->tenant();
            $perMinute = $tenant?->limit('api_requests_per_minute');
            $userKey = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return array_values(array_filter([
                $tenant !== null && $perMinute !== null ? Limit::perMinute($perMinute)->by('tenant:'.$tenant->getKey()) : null,
                Limit::perMinute(120)->by('tenant-user:'.($tenant?->getKey() ?? 0).':'.$userKey),
            ]));
        });

        // Provider webhooks arrive in bursts from one relay IP: limit per tenant slug instead.
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(600)->by('webhooks:'.$request->route('tenantSlug')));

        // Repurchase links are opened by customers: a generous budget per IP.
        RateLimiter::for('repurchase-links', fn (Request $request) => Limit::perMinute(60)->by('repurchase-links:'.$request->ip()));

        // Own-domain lookups: the front asks once per page load.
        RateLimiter::for('tenant-domains', fn (Request $request) => Limit::perMinute(60)->by('tenant-domains:'.$request->ip()));

        // Company color and logo: two requests per page load, often many people behind one office IP.
        RateLimiter::for('tenant-branding', fn (Request $request) => Limit::perMinute(300)->by('tenant-branding:'.$request->ip()));

        // Personal data-form links: per IP (the link itself locks after a few wrong checks).
        RateLimiter::for('data-forms', fn (Request $request) => Limit::perMinute(30)->by('data-forms:'.$request->ip()));

        // Web-to-lead forms: per IP and per tenant, so a bot cannot flood a tenant's leads.
        RateLimiter::for('lead-forms', fn (Request $request) => [
            Limit::perMinute(10)->by('lead-forms-ip:'.$request->ip()),
            Limit::perMinute(120)->by('lead-forms:'.$request->route('tenantSlug')),
        ]);

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:'.strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(20)->by('login-ip:'.$request->ip()),
        ]);

        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(5)->by('2fa:'.$request->input('challenge').'|'.$request->ip()));
    }
}
