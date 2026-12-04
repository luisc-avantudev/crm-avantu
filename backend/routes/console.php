<?php

use App\Domain\Accounts\Actions\GenerateCommercialTasks;
use App\Domain\Communications\Actions\MaterializeDueJourneys;
use App\Domain\Insights\Actions\RecalculateAccountInsights;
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

Artisan::command('insights:recalculate', function (): int {
    if (Feature::active('b2c')) {
        app(RecalculateAccountInsights::class)->handle();
    }

    return self::SUCCESS;
})->purpose('Recalculate account cycles, scores and segments');
Schedule::command('tenants:run insights:recalculate')->dailyAt('02:00')->onOneServer();

Artisan::command('commercial:generate-tasks', function (): int {
    if (Feature::active('b2c')) {
        $this->info('Generated '.app(GenerateCommercialTasks::class)->handle().' new follow-up tasks.');
    }

    return self::SUCCESS;
})->purpose('Generate commercial follow-up tasks from purchase cycles');
Schedule::command('tenants:run commercial:generate-tasks')->dailyAt('06:00')->onOneServer();

Artisan::command('communications:dispatch-due', function (): int {
    $queued = app(MaterializeDueJourneys::class)->handle();
    $this->info("Queued {$queued} communication(s).");

    return self::SUCCESS;
})->purpose('Materialize due tenant communication journeys');
Schedule::command('tenants:run communications:dispatch-due')->dailyAt('06:30')->onOneServer();

Artisan::command('communications:dispatch-due', function (): int {
    $queued = app(MaterializeDueJourneys::class)->handle();
    $this->info("Queued {$queued} communication(s).");

    return self::SUCCESS;
})->purpose('Materialize due tenant communication journeys');
Schedule::command('tenants:run communications:dispatch-due')->dailyAt('06:30')->onOneServer();
