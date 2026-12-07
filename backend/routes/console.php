<?php

use App\Domain\Accounts\Actions\GenerateCommercialTasks;
use App\Domain\Analytics\Jobs\RefreshAnalyticsJob;
use App\Domain\Communications\Actions\MaterializeDueJourneys;
use App\Domain\Insights\Actions\RecalculateAccountInsights;
use App\Domain\Integrations\Actions\CheckStockAlerts;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Laravel\Pennant\Feature;

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
|
| Anything that touches tenant data runs through `tenants:run`, which sets
| the tenant context (and therefore RLS) once per active tenant. Without a
| context a task only sees platform rows.
|
*/

// Audit log retention: each tenant's log, then the platform log.
Schedule::command('tenants:run activitylog:clean')->dailyAt('03:00')->onOneServer();
Schedule::command('activitylog:clean')->dailyAt('03:30')->onOneServer();

Schedule::command('horizon:snapshot')->everyFiveMinutes();

Artisan::command('insights:recalculate', function (RecalculateAccountInsights $recalculate): void {
    if (Feature::active('b2c')) {
        $recalculate->handle();
    }
})->purpose('Recalculate purchase cycles, scores and segments of the current tenant');
Schedule::command('tenants:run insights:recalculate')->dailyAt('02:00')->onOneServer();

Artisan::command('commercial:generate-tasks', function (GenerateCommercialTasks $generate): void {
    if (Feature::active('b2c')) {
        $this->info('Generated '.$generate->handle().' new follow-up tasks.');
    }
})->purpose('Fill the commercial inbox from purchase cycles, segments and scores');
Schedule::command('tenants:run commercial:generate-tasks')->dailyAt('06:00')->onOneServer();

Artisan::command('communications:dispatch-due', function (MaterializeDueJourneys $materialize): void {
    $this->info('Queued '.$materialize->handle().' communication(s).');
})->purpose('Schedule and queue the journey messages that are due');
Schedule::command('tenants:run communications:dispatch-due')->dailyAt('06:30')->onOneServer();

Artisan::command('integrations:check-stock', function (CheckStockAlerts $check): void {
    if (Feature::active('b2c')) {
        $result = $check->handle();
        $this->info("Stock alerts: {$result['opened']} opened, {$result['resolved']} resolved, {$result['open']} open.");
    }
})->purpose('Open or resolve out-of-stock alerts for products with expected demand');
// Hourly, and right before the reminders are scheduled (06:30) so they see fresh stock.
Schedule::command('tenants:run integrations:check-stock')->hourlyAt(15)->onOneServer();

Artisan::command('analytics:refresh {--now : Run in this process instead of queueing a job}', function (TenantContext $context): void {
    if (! Feature::active('analytics')) {
        return;
    }
    $tenantId = (int) $context->id();
    if ($this->option('now')) {
        RefreshAnalyticsJob::dispatchSync($tenantId);
    } else {
        RefreshAnalyticsJob::dispatch($tenantId);
    }
    $this->info('Analytics refresh '.($this->option('now') ? 'done.' : 'queued.'));
})->purpose('Rebuild the precalculated analytics (monthly metrics, cohorts, transitions, journey results) of the current tenant');
// After the nightly insights recalculation (02:00), which updates cycles and segments.
Schedule::command('tenants:run analytics:refresh')->dailyAt('02:30')->onOneServer();
