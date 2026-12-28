<?php

use App\Domain\Accounts\Actions\GenerateCommercialTasks;
use App\Domain\Accounts\Actions\RecalculateCustomRecords;
use App\Domain\Analytics\Jobs\RefreshAnalyticsJob;
use App\Domain\Billing\Actions\RunBilling;
use App\Domain\Communications\Actions\MaterializeDueJourneys;
use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeMessages;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Bridge\EmailOptOuts;
use App\Domain\Communications\Campaigns\SyncCampaigns;
use App\Domain\Communications\WhatsApp\BridgeLine;
use App\Domain\Communications\WhatsApp\SyncBridgeConversations;
use App\Domain\Demo\Actions\DeletePurchaseDemo;
use App\Domain\Demo\Actions\LoadPurchaseDemo;
use App\Domain\Demo\PurchaseDemoData;
use App\Domain\Insights\Actions\RecalculateAccountInsights;
use App\Domain\Integrations\Actions\CheckStockAlerts;
use App\Domain\Integrations\Actions\SyncFromEsuite;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Sales\Actions\GenerateRepurchaseOpportunities;
use App\Domain\Sales\Models\Quote;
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

Artisan::command('custom-objects:recalculate', function (RecalculateCustomRecords $recalculate): void {
    $this->info($recalculate->handle().' registros actualizados.');
})->purpose('Recalculate date-dependent calculated fields (e.g. pet age and life stage) of the current tenant');
Schedule::command('tenants:run custom-objects:recalculate')->dailyAt('01:50')->onOneServer();

Artisan::command('insights:recalculate', function (RecalculateAccountInsights $recalculate): void {
    // B2B uses the purchase cycles too (repurchase opportunities).
    if (Feature::active('b2c') || Feature::active('b2b')) {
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

Artisan::command('campaigns:sync', function (SyncCampaigns $sync): void {
    if (Feature::active('b2c')) {
        $result = $sync->handle();
        $this->info("Campaigns: {$result['synced']} synced, {$result['failed']} failed, {$result['recipients']} recipient(s) changed.");
    }
})->purpose('Refresh the local copy of campaigns sent through Bridge (status and per-recipient results)');
// Bridge owns campaign results; the webhook brings them sooner, this reconciles everything.
Schedule::command('tenants:run campaigns:sync')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();

Artisan::command('communications:bridge-sync', function (TenantContext $context): void {
    $settings = BridgeSettings::of($context->getOrFail());
    if (Feature::active('b2c') && $settings->configured()) {
        $result = (new BridgeMessages(BridgeClient::forSettings($settings)))->syncStatuses();
        $this->info("Journey messages through Bridge: {$result['checked']} checked, {$result['changed']} changed.");
        $optOuts = EmailOptOuts::register($settings);
        $this->info("Email opt-outs in Bridge: {$optOuts['registered']} registered, {$optOuts['failed']} failed.");
    }
})->purpose('Refresh the delivery status of journey WhatsApp messages and emails sent through Bridge, and register email opt-outs there');
Schedule::command('tenants:run communications:bridge-sync')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer();

Artisan::command('conversations:bridge-sync', function (TenantContext $context, SyncBridgeConversations $sync): void {
    $tenant = $context->getOrFail();
    $line = BridgeLine::of($tenant);
    // With Bridge's notifications on, this only recovers the lost ones and links the replies just sent.
    if ($line === null || ! Feature::active('b2c') || ($line->webhookSecret !== null && now()->minute % 5 !== 0 && ! SyncBridgeConversations::awaitsId($line))) {
        return;
    }
    $result = $sync->handle($tenant, $line);
    $this->info("Conversations through Bridge: {$result['received']} event(s), {$result['stored']} new.");
})->purpose('Fetch the WhatsApp messages of companies that answer through Bridge');
Schedule::command('tenants:run conversations:bridge-sync')->everyMinute()->withoutOverlapping(10)->onOneServer();

Artisan::command('integrations:check-stock', function (CheckStockAlerts $check): void {
    if (Feature::active('b2c')) {
        $result = $check->handle();
        $this->info("Stock alerts: {$result['opened']} opened, {$result['resolved']} resolved, {$result['open']} open.");
    }
})->purpose('Open or resolve out-of-stock alerts for products with expected demand');
// Hourly, and right before the reminders are scheduled (06:30) so they see fresh stock.
Schedule::command('tenants:run integrations:check-stock')->hourlyAt(15)->onOneServer();

Artisan::command('esuite:sync
        {--only= : Comma-separated parts: products, customers, invoices (default: all)}
        {--from-id= : Walk invoices from this eSuite id instead of the saved cursor}
        {--max= : Most invoice ids to try in this run}', function (SyncFromEsuite $sync): int {
    $integration = Integration::query()->where('provider', 'esuite')->where('status', 'active')->first();
    if ($integration === null) {
        return 0; // This tenant does not use eSuite.
    }
    $option = $this->option('only');
    $only = array_filter(array_map('trim', explode(',', is_string($option) ? $option : '')));
    $results = $sync->handle(
        $integration,
        $only === [] ? SyncFromEsuite::PARTS : array_values($only),
        is_numeric($this->option('from-id')) ? (int) $this->option('from-id') : null,
        is_numeric($this->option('max')) ? (int) $this->option('max') : null,
        progress: fn (string $line) => $this->line($line),
    );
    foreach ($results as $part => $stats) {
        $this->info("{$part}: {$stats['read']} leídos, {$stats['created']} creados, {$stats['updated']} actualizados, {$stats['failed']} omitidos".($stats['error'] ? " — error: {$stats['error']}" : ''));
    }

    return collect($results)->contains(fn (array $stats) => $stats['error'] !== null) ? 1 : 0;
})->purpose('Pull catalog, customers and invoices from eSuite (read-only)');
// Catalog and new invoices every hour; the customer master (no change cursor) once a night.
Schedule::command("tenants:run 'esuite:sync --only=products,invoices'")->hourlyAt(40)->withoutOverlapping(120)->runInBackground()->onOneServer();
Schedule::command("tenants:run 'esuite:sync --only=customers'")->dailyAt('01:30')->withoutOverlapping(240)->runInBackground()->onOneServer();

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

Artisan::command('sales:generate-opportunities', function (GenerateRepurchaseOpportunities $generate): void {
    if (Feature::active('b2b')) {
        $this->info('Created '.$generate->handle().' repurchase opportunities.');
    }
})->purpose('Open B2B opportunities for organization accounts with an overdue repurchase');
// After the nightly cycles (02:00).
Schedule::command('tenants:run sales:generate-opportunities')->dailyAt('06:15')->onOneServer();

Artisan::command('sales:expire-quotes', function (): void {
    if (Feature::active('b2b')) {
        $expired = Quote::query()->where('status', 'sent')->where('valid_until', '<', now()->toDateString())->update(['status' => 'expired', 'updated_at' => now()]);
        $this->info("Expired {$expired} quotes.");
    }
})->purpose('Mark sent quotes past their validity date as expired');
Schedule::command('tenants:run sales:expire-quotes')->dailyAt('00:30')->onOneServer();

// Subscription billing (platform, not per tenant): issues invoices, marks
// past due subscriptions and suspends tenants for nonpayment. docs/billing.md
Artisan::command('billing:run', function (RunBilling $run): void {
    $result = $run->handle();
    $this->info("Billing: {$result['subscriptions']} subscriptions reconciled, {$result['started']} started.");
})->purpose('Issue subscription invoices, mark past due subscriptions and suspend tenants that did not pay');
Schedule::command('billing:run')->dailyAt('05:00')->onOneServer();

/*
| Demo purchase history (fictitious) in its own tenant, demo-mascotas, to try
| recompra, analítica, segmentos and grupos de control without real data.
| See docs/datos-demo.md. Never runs on a schedule.
*/
Artisan::command('demo:purchases
        {--delete : Remove the demo tenant and all its data}
        {--customers=240 : How many fictitious customers}
        {--seed='.PurchaseDemoData::DEFAULT_SEED.' : Random seed (same seed, same data)}', function (LoadPurchaseDemo $load, DeletePurchaseDemo $remove): int {
    if ($this->option('delete')) {
        $this->info($remove->handle()
            ? 'Empresa demo '.LoadPurchaseDemo::SLUG.' borrada con todos sus datos.'
            : 'No hay empresa demo '.LoadPurchaseDemo::SLUG.'; nada que borrar.');

        return 0;
    }
    $customers = max(10, min(5000, (int) $this->option('customers')));
    $result = $load->handle((int) $this->option('seed'), $customers, fn (string $line) => $this->line($line));
    $this->info("Listo: {$result['customers']} clientes, {$result['invoices']} facturas y {$result['reminders']} recordatorios en la empresa demo.");
    $this->line('Entra con '.LoadPurchaseDemo::OWNER_EMAIL.' / password en http://'.LoadPurchaseDemo::SLUG.'.localhost:3000');

    return 0;
})->purpose('Load (or --delete) a fictitious 12-month purchase history in the demo-mascotas tenant');
