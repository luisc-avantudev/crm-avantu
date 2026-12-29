<?php

namespace App\Domain\Integrations\Actions;

use App\Domain\Accounts\Actions\DuplicateAccounts;
use App\Domain\Accounts\Actions\IngestOrders;
use App\Domain\Accounts\Actions\SyncProducts;
use App\Domain\Accounts\Models\Account;
use App\Domain\Insights\Jobs\RecalculateAccountInsightsJob;
use App\Domain\Integrations\Esuite\EsuiteClient;
use App\Domain\Integrations\Esuite\EsuiteConfig;
use App\Domain\Integrations\Esuite\EsuiteMapper;
use App\Domain\Integrations\Esuite\EsuitePriceList;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\Models\IntegrationRun;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/**
 * Pulls catalog, customers and invoices from eSuite into the CRM's own tables
 * (the guide's rule: never compute a customer against the ERP live). Each part
 * is a logged IntegrationRun and keeps its cursor in the integration config:
 *
 *   products   GET /items?updated_since=…            cursor: items_since
 *   customers  GET /providers?vinculocomercial=CLIENTE (full pass, no cursor)
 *   invoices   GET /invoices/?id=N, N = last + 1 …   cursor: last_invoice_id
 *
 * eSuite has no invoice listing yet, so invoices are walked id by id and the
 * walk stops after a run of ids that do not exist (the end, for now).
 *
 * @phpstan-type Stats array{read: int, created: int, updated: int, failed: int, error: string|null}
 * @phpstan-type Errors list<array{message: string}>
 */
final class SyncFromEsuite
{
    public const PARTS = ['products', 'customers', 'invoices'];

    /** Orders handed to IngestOrders at a time. */
    private const ORDER_BATCH = 100;

    public function __construct(
        private readonly EsuiteMapper $mapper,
        private readonly SyncProducts $products,
        private readonly IngestOrders $orders,
        private readonly TenantContext $context,
        private readonly DuplicateAccounts $duplicates,
    ) {}

    /**
     * @param  list<string>  $parts
     * @param  Closure(string): void|null  $progress
     * @return array<string, Stats>
     */
    public function handle(Integration $integration, array $parts = self::PARTS, ?int $fromInvoiceId = null, ?int $maxInvoices = null, ?EsuiteClient $client = null, ?Closure $progress = null): array
    {
        $config = EsuiteConfig::of($integration);
        if ($config === null) {
            throw new ConnectorUnavailable('La integración con eSuite no está configurada (URL, API key, usuario y contraseña).');
        }
        $client ??= EsuiteClient::fromConfig($config);
        $progress ??= fn (string $line) => null;

        $results = [];
        foreach (array_values(array_intersect(self::PARTS, $parts)) as $part) {
            $run = IntegrationRun::query()->create(['operation' => 'esuite_'.$part, 'source' => EsuiteConfig::SOURCE, 'started_at' => now()]);
            $stats = ['read' => 0, 'created' => 0, 'updated' => 0, 'failed' => 0, 'error' => null];
            $errors = [];
            // The run row is updated after every page, so the screen can show the progress.
            $report = function (string $line) use ($run, &$stats, &$errors, $progress): void {
                $run->update(['read' => $stats['read'], 'created' => $stats['created'], 'updated' => $stats['updated'], 'failed' => $stats['failed'], 'errors' => array_slice($errors, 0, 100)]);
                $progress($line);
            };
            try {
                match ($part) {
                    'products' => $this->syncProducts($integration, $config, $client, $stats, $report),
                    'customers' => $this->syncCustomers($client, $stats, $errors, $report),
                    'invoices' => $this->syncInvoices($integration, $config, $client, $stats, $errors, $report, $fromInvoiceId, $maxInvoices),
                };
            } catch (ConnectorUnavailable $error) {
                $stats['error'] = $error->getMessage();
                $errors[] = ['message' => $error->getMessage()];
            }
            $run->update(['finished_at' => now(), 'read' => $stats['read'], 'created' => $stats['created'], 'updated' => $stats['updated'], 'failed' => $stats['failed'], 'errors' => array_slice($errors, 0, 100)]);
            $results[$part] = $stats;
        }

        $failed = array_filter(array_column($results, 'error'));
        $integration->forceFill([
            'last_synced_at' => $failed === [] ? now() : $integration->last_synced_at,
            'last_error' => $failed === [] ? null : mb_substr(implode(' | ', $failed), 0, 1000),
        ])->save();

        return $results;
    }

    /** @param Stats $stats */
    private function syncProducts(Integration $integration, EsuiteConfig $config, EsuiteClient $client, array &$stats, Closure $progress): void
    {
        $startedAt = now();
        $list = EsuitePriceList::resolve($client, $config);
        // eSuite answers 422 to a bare date and 500 to a timestamp with a zone ("Z" or "+00:00"):
        // it wants the local time without a zone. A few minutes of overlap cost nothing (upserts).
        // When the price list changes every product is read again: their prices did, their updated_at did not.
        $sameList = $this->cursor($integration, 'items_price_list') === ($list === null ? null : (string) $list);
        $saved = $sameList ? $this->cursor($integration, 'items_since') : null;
        $since = $saved === null ? null : Carbon::parse($saved)->setTimezone($this->context->getOrFail()->timezone)->subMinutes(10)->format('Y-m-d\TH:i:s');
        foreach ($client->pages('/items', ['updated_since' => $since, 'listaprecio_id' => $list]) as $rows) {
            $mapped = array_values(array_filter(array_map(fn (array $row) => $this->mapper->product($row, $list), $rows)));
            $stats['read'] += count($rows);
            $stats['failed'] += count($rows) - count($mapped);
            if ($mapped !== []) {
                $result = $this->products->handle(EsuiteConfig::SOURCE, $mapped);
                $stats['created'] += $result['created'];
                $stats['updated'] += $result['updated'];
            }
            $progress("Productos: {$stats['read']} leídos");
        }
        // Only a complete pass moves the cursor, so an interrupted one is repeated.
        $this->saveCursor($integration, 'items_since', $startedAt->toIso8601String());
        $this->saveCursor($integration, 'items_price_list', $list ?? '');
    }

    /**
     * Matches by document only (email or phone could join two people who share them). The
     * accounts are indexed in memory by normalized document once per run: asking the database
     * per customer meant scanning the whole table each time, which took hours for 44,000.
     * An ambiguous document is left for manual reconciliation.
     *
     * @param  Stats  $stats
     * @param  Errors  $errors
     */
    private function syncCustomers(EsuiteClient $client, array &$stats, array &$errors, Closure $progress): void
    {
        /** @var array<string, list<array{id: int, document_type: string|null, email: string|null, phone: string|null, zone: string|null, preferred_channel: string|null}>> $known */
        $known = [];
        foreach (Account::query()->whereNotNull('document_number')->toBase()->select(['id', 'document_number', 'document_type', 'email', 'phone', 'zone', 'preferred_channel'])->cursor() as $row) {
            $key = $this->documentKey((string) $row->document_number);
            if ($key !== '') {
                $known[$key][] = ['id' => (int) $row->id, 'document_type' => $row->document_type, 'email' => $row->email, 'phone' => $row->phone, 'zone' => $row->zone, 'preferred_channel' => $row->preferred_channel];
            }
        }

        foreach ($client->pages('/providers', ['vinculocomercial' => 'CLIENTE']) as $rows) {
            DB::transaction(function () use ($rows, &$stats, &$errors, &$known): void {
                foreach ($rows as $row) {
                    $stats['read']++;
                    $customer = $this->mapper->customer($row);
                    if ($customer === null) {
                        $stats['failed']++;

                        continue;
                    }
                    $this->upsertCustomer($customer, $known, $stats, $errors);
                }
            });
            $progress("Clientes: {$stats['read']} leídos");
        }
    }

    /**
     * @param  array{name: string, document_type: string|null, document_number: string, email: string|null, phone: string|null, zone: string|null, preferred_channel: string|null}  $customer
     * @param  array<string, list<array{id: int, document_type: string|null, email: string|null, phone: string|null, zone: string|null, preferred_channel: string|null}>>  $known
     * @param  Stats  $stats
     * @param  Errors  $errors
     */
    private function upsertCustomer(array $customer, array &$known, array &$stats, array &$errors): void
    {
        $key = $this->documentKey($customer['document_number']);
        $this->duplicates->lock($key);
        if (! isset($known[$key])) {
            // Someone may have created the customer after the run indexed the accounts.
            foreach (Account::query()->where('document_key', $key)->get() as $row) {
                $known[$key][] = ['id' => (int) $row->id, 'document_type' => $row->document_type, 'email' => $row->email, 'phone' => $row->phone, 'zone' => $row->zone, 'preferred_channel' => $row->preferred_channel];
            }
        }
        $matches = $known[$key] ?? [];
        if (count($matches) > 1) {
            $stats['failed']++;
            $errors[] = ['message' => 'Documento con más de una cuenta en el CRM; se deja para conciliar.'];

            return;
        }
        if ($matches === []) {
            $account = Account::query()->create(['type' => 'person', ...$customer, 'document_number' => $key]);
            $known[$key][] = ['id' => (int) $account->id, 'document_type' => $account->document_type, 'email' => $account->email, 'phone' => $account->phone, 'zone' => $account->zone, 'preferred_channel' => $account->preferred_channel];
            $stats['created']++;

            return;
        }
        // Fill only what the CRM does not have: the team's edits win.
        $current = $matches[0];
        $changes = [];
        foreach (['document_type', 'email', 'phone', 'zone', 'preferred_channel'] as $field) {
            if (blank($current[$field]) && $customer[$field] !== null) {
                $changes[$field] = $customer[$field];
            }
        }
        if ($changes !== []) {
            Account::query()->whereKey($current['id'])->update($changes);
            $known[$key][0] = [...$current, ...$changes];
            $stats['updated']++;
        }
    }

    private function documentKey(string $document): string
    {
        return DuplicateAccounts::key($document);
    }

    /**
     * @param  Stats  $stats
     * @param  Errors  $errors
     */
    private function syncInvoices(Integration $integration, EsuiteConfig $config, EsuiteClient $client, array &$stats, array &$errors, Closure $progress, ?int $fromId, ?int $max): void
    {
        $last = $fromId !== null ? $fromId - 1 : (int) ($this->cursor($integration, 'last_invoice_id') ?? $config->invoiceStartId - 1);
        $max ??= $config->maxInvoicesPerRun;
        $id = $last;
        $misses = 0;
        /** @var array<string, array<string, mixed>> $batch */
        $batch = [];
        /** @var list<int> $accountIds */
        $accountIds = [];

        $delayMs = $config->delayMs;
        $throttled = $client->throttled;
        try {
            for ($tried = 0; $tried < $max && $misses < $config->maxMissesInARow; $tried++) {
                $id++;
                if ($tried > 0 && $delayMs > 0) {
                    Sleep::for($delayMs)->milliseconds();
                }
                $json = $client->get('/invoices/', ['id' => $id]);
                // eSuite limits the requests per minute: after a 429 go slower for the rest of the run.
                if ($client->throttled > $throttled) {
                    $throttled = $client->throttled;
                    $delayMs = min(3000, max(300, $delayMs * 2));
                }
                $invoice = is_array($json['data'] ?? null) && ! array_is_list($json['data']) ? $json['data'] : $json;
                if ($invoice === null || $invoice === []) {
                    $misses++;

                    continue;
                }
                $misses = 0;
                $last = $id;
                $stats['read']++;
                $order = $this->mapper->order($id, $invoice, $config->finalConsumerIds);
                if ($order === null) {
                    $stats['failed']++;
                    $errors[] = ['message' => "Factura {$id} sin fecha o sin líneas; se omite."];
                } else {
                    // The same number seen twice in a batch keeps the latest version.
                    $batch[(string) $order['external_id']] = $order;
                }
                if (count($batch) >= self::ORDER_BATCH) {
                    $accountIds = [...$accountIds, ...$this->ingest($batch, $stats)];
                    $batch = [];
                    $this->saveCursor($integration, 'last_invoice_id', $last);
                    $progress("Facturas: hasta el id {$last}, {$stats['read']} leídas");
                }
            }
        } finally {
            // Also when eSuite fails half way: what was read is kept and the next run continues from it.
            $accountIds = [...$accountIds, ...$this->ingest($batch, $stats)];
            $this->saveCursor($integration, 'last_invoice_id', $last);
            $progress("Facturas: hasta el id {$last}, {$stats['read']} leídas");
        }

        $accountIds = array_values(array_unique($accountIds));
        if ($accountIds !== []) {
            dispatch(new RecalculateAccountInsightsJob((int) $this->context->id(), $accountIds));
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $orders
     * @param  Stats  $stats
     * @return list<int> the accounts whose purchases changed
     */
    private function ingest(array $orders, array &$stats): array
    {
        if ($orders === []) {
            return [];
        }
        $result = $this->orders->handle(EsuiteConfig::SOURCE, array_values($orders));
        $stats['created'] += $result['created'];
        $stats['updated'] += $result['updated'];

        return $result['account_ids'];
    }

    private function cursor(Integration $integration, string $name): ?string
    {
        $value = $integration->config['cursors'][$name] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    private function saveCursor(Integration $integration, string $name, string|int $value): void
    {
        $config = $integration->config ?? [];
        $config['cursors'] = [...($config['cursors'] ?? []), $name => $value];
        $integration->forceFill(['config' => $config])->save();
    }
}
