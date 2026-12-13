<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Accounts\Actions\GenerateCommercialTasks;
use App\Domain\Accounts\Actions\ResolveCalculatedFields;
use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Accounts\Models\Order;
use App\Domain\Accounts\Models\Product;
use App\Domain\Analytics\Actions\RefreshAnalytics;
use App\Domain\Analytics\Support\Holdout;
use App\Domain\Billing\Actions\ChangeSubscriptionPlan;
use App\Domain\Billing\Actions\VoidInvoice;
use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\SubscriptionInvoice;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Demo\PurchaseDemoData;
use App\Domain\Insights\Actions\RecalculateAccountInsights;
use App\Domain\Integrations\Actions\CheckStockAlerts;
use App\Domain\Integrations\Actions\SyncFromEsuite;
use App\Domain\Integrations\Actions\SyncInventory;
use App\Domain\Integrations\Esuite\EsuiteConfig;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Tenancy\Actions\CreateTenant;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Loads the fictitious purchase history (PurchaseDemoData) into a demo tenant
 * of its own, so recompra, analítica, segmentos, grupos de control and the
 * reports can be reviewed before the real eSuite history arrives.
 *
 * The data goes through the real eSuite sync (SyncFromEsuite): only eSuite's
 * HTTP API is simulated, in memory, for this process. So products, customers
 * and invoices land in the CRM exactly as the real ones will (source
 * `esuite`, invoice number as external_id), and the real history replaces
 * nothing here: it goes to the real tenant.
 *
 * Idempotent: running it again updates the same records (upserts by eSuite
 * code, document and invoice number) and rebuilds the demo reminders.
 * DeletePurchaseDemo removes the whole demo tenant.
 */
final class LoadPurchaseDemo
{
    public const SLUG = 'demo-mascotas';

    public const OWNER_EMAIL = 'demo-mascotas@crm.local';

    /** Simulated eSuite: a reserved domain (.invalid) that never resolves. */
    public const ESUITE_URL = 'https://esuite-demo.invalid';

    public const PACK = 'retail-mascotas';

    public function __construct(
        private readonly TenantContext $context,
        private readonly CreateTenant $createTenant,
        private readonly SyncFromEsuite $sync,
        private readonly ResolveCalculatedFields $calculations,
    ) {}

    /**
     * @param  Closure(string): void|null  $progress
     * @return array{tenant: Tenant, customers: int, invoices: int, reminders: int, created: bool}
     */
    public function handle(int $seed = PurchaseDemoData::DEFAULT_SEED, int $customers = 240, ?Closure $progress = null): array
    {
        $progress ??= fn (string $line) => null;
        [$tenant, $created] = $this->tenant($seed);
        $progress($created ? 'Empresa demo creada: '.self::SLUG : 'Empresa demo existente: '.self::SLUG.' (se actualiza)');

        return $this->context->run($tenant, function (Tenant $tenant) use ($seed, $customers, $progress, $created) {
            $data = new PurchaseDemoData($seed, $customers, CarbonImmutable::now($tenant->timezone));
            $integration = $this->integration();

            $api = new DemoEsuiteApi($data->items(), $data->providers());
            Http::fake([self::ESUITE_URL.'/*' => fn (HttpRequest $request) => $api->respond($request)]);

            $this->report($this->sync->handle($integration, ['products', 'customers']), $progress);
            $this->configureProducts();
            $this->loadStock($data, $tenant);
            $progress('Stock: '.count(PurchaseDemoData::OUT_OF_STOCK).' productos agotados, revisión de stock activa');
            $accounts = Account::query()->whereIn('document_number', array_column($data->customers(), 'document'))->pluck('id', 'document_number')->all();
            $this->enrichAccounts($data->customers(), $accounts, $tenant);
            $progress('Clientes: '.count($accounts).' con contacto, consentimiento y mascotas');

            $journeys = CommunicationJourney::query()->whereIn('key', ['reposicion-3-dias-antes', 'reposicion-dia-estimado'])->get()->keyBy('key');
            $history = $data->history(fn (string $journey, string $document) => isset($journeys[$journey], $accounts[$document])
                && Holdout::inControl($journeys[$journey], (int) $accounts[$document]));
            $api->invoices = $history['invoices'];
            $results = $this->sync->handle($integration, ['invoices'], fromInvoiceId: 1, maxInvoices: count($history['invoices']) + 5);
            $this->report($results, $progress);
            // Invoices of an earlier run that this one no longer has (e.g. fewer customers).
            Order::query()->where('source', EsuiteConfig::SOURCE)->where('external_id', 'like', PurchaseDemoData::INVOICE_PREFIX.'%')
                ->whereNotIn('external_id', array_map(fn (array $invoice) => $invoice['numero_factura'], $history['invoices']))->delete();

            $reminders = $this->reminders($history['reminders'], $accounts, $journeys->all(), $tenant);
            $progress("Recordatorios históricos: {$reminders} (con grupo de control)");

            $progress('Recalculando ciclos, puntajes y segmentos…');
            app(RecalculateAccountInsights::class)->handle();
            $tasks = app(GenerateCommercialTasks::class)->handle();
            $progress("Bandeja comercial: {$tasks} tareas nuevas");
            $alerts = app(CheckStockAlerts::class)->handle();
            $progress("Alertas de agotados: {$alerts['open']}");
            $progress('Recalculando analítica…');
            app(RefreshAnalytics::class)->handle();

            return ['tenant' => $tenant, 'customers' => count($accounts), 'invoices' => count($history['invoices']), 'reminders' => $reminders, 'created' => $created];
        });
    }

    /** @return array{0: Tenant, 1: bool} */
    private function tenant(int $seed): array
    {
        $tenant = Tenant::query()->where('slug', self::SLUG)->first();
        if ($tenant !== null) {
            if (! DeletePurchaseDemo::isDemo($tenant)) {
                throw new RuntimeException('Ya existe una empresa con el slug '.self::SLUG.' que no fue creada por los datos demo. No se toca.');
            }

            return [$tenant, false];
        }

        $owner = User::query()->firstOrCreate(['email' => self::OWNER_EMAIL], ['name' => 'Demo Mascotas', 'password' => 'password']);
        $tenant = $this->createTenant->handle([
            'slug' => self::SLUG,
            'name' => 'Tienda de Mascotas DEMO (datos ficticios)',
            'plan' => 'growth',
            'currency' => 'COP',
            'timezone' => 'America/Bogota',
            'locale' => 'es-CO',
        ], $owner, self::PACK);
        $tenant->forceFill([
            'settings' => [...($tenant->settings ?? []), DeletePurchaseDemo::MARKER => ['seed' => $seed, 'created_at' => now()->toIso8601String()]],
            'onboarding_completed_at' => now(),
        ])->save();

        // A demo is not billed: no price, and the first invoice is voided.
        app(ChangeSubscriptionPlan::class)->handle($tenant, price: 0.0);
        SubscriptionInvoice::query()->where('tenant_id', $tenant->id)->where('status', '!=', InvoiceStatus::Void)->get()
            ->each(fn (SubscriptionInvoice $invoice) => app(VoidInvoice::class)->handle($invoice, 'Empresa demo: no se factura.'));

        return [$tenant->refresh(), true];
    }

    /**
     * Disabled, so the hourly eSuite sync never calls the fake URL; the demo
     * runs the sync itself.
     */
    private function integration(): Integration
    {
        $integration = Integration::query()->first() ?? new Integration;
        $integration->fill([
            'provider' => 'esuite',
            'status' => 'disabled',
            'config' => [
                ...($integration->config ?? []),
                'base_url' => self::ESUITE_URL,
                'invoice_start_id' => 1,
                'max_misses_in_a_row' => 3,
                'delay_ms' => 0,
                'final_consumer_ids' => [PurchaseDemoData::FINAL_CONSUMER],
            ],
            'credentials' => ['api_key' => 'demo', 'username' => 'demo', 'password' => 'demo'],
        ])->save();

        return $integration;
    }

    /**
     * The stock eSuite would report, stored like a pushed inventory snapshot
     * (the demo integration is disabled, so the snapshot connector answers),
     * and the stock check turned on so reminders look at it.
     */
    private function loadStock(PurchaseDemoData $data, Tenant $tenant): void
    {
        app(SyncInventory::class)->handle(EsuiteConfig::SOURCE, $data->stock());
        $settings = RepurchaseSettings::fromArray([...(array) ($tenant->settings['repurchase'] ?? []), 'stock_check' => true]);
        $tenant->forceFill(['settings' => [...($tenant->settings ?? []), 'repurchase' => $settings->toArray()]])->save();
    }

    /** What the store team configures in the CRM (the eSuite sync never touches these fields). */
    private function configureProducts(): void
    {
        foreach (PurchaseDemoData::catalog() as $item) {
            Product::query()->where('source', EsuiteConfig::SOURCE)->where('external_id', $item['code'])->update([
                'recurrence_type' => $item['recurrence'],
                'cycle_days' => $item['cycle'],
                'reminder_days' => $item['reminder'],
                'substitute_group' => $item['group'],
            ]);
        }
    }

    /**
     * Pack fields, a primary contact (most with WhatsApp consent) and the pets.
     *
     * @param  list<array<string, mixed>>  $customers
     * @param  array<string, int>  $accounts  document → account id
     */
    private function enrichAccounts(array $customers, array $accounts, Tenant $tenant): void
    {
        $pets = CustomObjectType::query()->where('key', 'mascotas')->first();
        $since = CarbonImmutable::now($tenant->timezone)->subMonths(PurchaseDemoData::MONTHS)->utc();

        DB::transaction(function () use ($customers, $accounts, $pets, $since): void {
            foreach ($customers as $customer) {
                $accountId = $accounts[$customer['document']] ?? null;
                if ($accountId === null) {
                    continue;
                }
                $account = Account::query()->findOrFail($accountId);
                $account->update(['custom_fields' => [
                    ...($account->custom_fields ?? []),
                    'especie_principal' => $customer['species'],
                    'numero_mascotas' => count($customer['pets']),
                    'acepta_domicilio' => $customer['delivery'],
                ]]);

                $contact = Contact::query()->firstOrCreate(['account_id' => $accountId, 'email' => $customer['email']], [
                    'first_name' => $customer['first_name'],
                    'last_name' => $customer['last_name'],
                    'phone' => $customer['phone'],
                    'is_primary' => true,
                ]);
                ContactCommunicationPreference::query()->updateOrCreate(['contact_id' => $contact->id, 'channel' => 'whatsapp'], [
                    'account_id' => $accountId,
                    'is_allowed' => $customer['consent'],
                    'consent_status' => $customer['consent'] ? 'granted' : 'unknown',
                    'consented_at' => $customer['consent'] ? $since : null,
                    'consent_source' => $customer['consent'] ? 'Datos demo' : null,
                    'legal_basis' => $customer['consent'] ? 'Autorización de tratamiento de datos (ficticia)' : null,
                ]);

                if ($pets !== null) {
                    foreach ($customer['pets'] as $pet) {
                        $record = CustomRecord::query()->where('object_type_id', $pets->id)->where('account_id', $accountId)
                            ->where('data->nombre', $pet['nombre'])->first();
                        $values = $this->calculations->handle($pets->fields, $pet);
                        $record === null
                            ? CustomRecord::query()->create(['object_type_id' => $pets->id, 'account_id' => $accountId, 'data' => $values])
                            : $record->update(['data' => $values]);
                    }
                }
            }
        });
    }

    /**
     * The reminders the journeys would have sent (or held back for the control
     * group) since they "went live", rebuilt on every run.
     *
     * @param  list<array{journey: string, document: string, product: string, anchor: string, scheduled: string, status: string}>  $reminders
     * @param  array<string, int>  $accounts
     * @param  array<string, CommunicationJourney>  $journeys
     */
    private function reminders(array $reminders, array $accounts, array $journeys, Tenant $tenant): int
    {
        CommunicationMessage::query()->where('dedupe_key', 'like', 'demo:%')->delete();
        $products = Product::query()->where('source', EsuiteConfig::SOURCE)->pluck('id', 'external_id')->all();
        $contacts = Contact::query()->where('is_primary', true)->pluck('id', 'account_id')->all();
        $now = now();
        $rows = [];
        foreach ($reminders as $reminder) {
            $journey = $journeys[$reminder['journey']] ?? null;
            $accountId = $accounts[$reminder['document']] ?? null;
            if ($journey === null || $accountId === null) {
                continue;
            }
            $scheduled = CarbonImmutable::parse($reminder['scheduled'], $tenant->timezone)->utc();
            $anchor = CarbonImmutable::parse($reminder['anchor'], $tenant->timezone)->utc();
            $held = $reminder['status'] === 'suppressed';
            $rows[] = [
                'tenant_id' => $tenant->id,
                'account_id' => $accountId,
                'contact_id' => $held ? null : ($contacts[$accountId] ?? null),
                'journey_id' => $journey->id,
                'template_id' => $journey->template_id,
                'product_id' => $products[$reminder['product']] ?? null,
                'channel' => $journey->channel,
                'status' => $reminder['status'],
                'suppression_reason' => $held ? Holdout::REASON : null,
                'dedupe_key' => 'demo:'.hash('sha256', implode('|', [$journey->id, $accountId, $reminder['product'], $reminder['anchor']])),
                'anchor_order_at' => $anchor,
                'scheduled_at' => $scheduled,
                'sent_at' => $held ? null : $scheduled->addMinutes(2),
                'metadata' => json_encode(['demo' => true, 'offset_days' => $journey->offset_days]),
                'created_at' => $scheduled,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('communication_messages')->insert($chunk);
        }

        return count($rows);
    }

    /**
     * @param  array<string, array{read: int, created: int, updated: int, failed: int, error: string|null}>  $results
     * @param  Closure(string): void  $progress
     */
    private function report(array $results, Closure $progress): void
    {
        $names = ['products' => 'Productos', 'customers' => 'Clientes', 'invoices' => 'Facturas'];
        foreach ($results as $part => $stats) {
            if ($stats['error'] !== null) {
                throw new RuntimeException("Sincronización demo de {$part} falló: {$stats['error']}");
            }
            $progress(($names[$part] ?? $part).": {$stats['read']} leídos de eSuite (simulado), {$stats['created']} creados, {$stats['updated']} actualizados, {$stats['failed']} omitidos");
        }
    }
}
