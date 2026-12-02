<?php

use Illuminate\Support\Facades\Schedule;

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
