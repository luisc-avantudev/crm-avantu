<?php

namespace App\Domain\Integrations\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Actions\SyncFromEsuite;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Integrations\Esuite\EsuiteConfig;
use App\Domain\Integrations\Http\Requests\UpdateConnectorRequest;
use App\Domain\Integrations\Jobs\SyncFromEsuiteJob;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\Models\IntegrationRun;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The tenant's inventory and price connector. Tokens and eSuite credentials
 * are stored encrypted and never returned.
 *
 * @tags Integraciones
 */
class ConnectorController extends Controller
{
    public function show(): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);

        return response()->json(['data' => $this->present(Integration::query()->first())]);
    }

    public function update(UpdateConnectorRequest $request, ConnectorManager $connectors): JsonResponse
    {
        $data = $request->validated();
        $integration = Integration::query()->first() ?? new Integration;
        $credentials = $integration->credentials ?? [];
        // Secrets are write-only: a blank field keeps the stored value.
        foreach (['token', 'api_key', 'username', 'password'] as $secret) {
            if (filled($data[$secret] ?? null)) {
                $credentials[$secret] = $data[$secret];
            }
        }
        $esuite = $data['provider'] === 'esuite';
        if ($esuite && collect(['api_key', 'username', 'password'])->contains(fn ($key) => blank($credentials[$key] ?? null))) {
            throw ValidationException::withMessages(['api_key' => 'La conexión con eSuite necesita API key, usuario y contraseña.']);
        }
        $integration->fill([
            'provider' => $data['provider'],
            'status' => $data['status'],
            'config' => [
                // Sync cursors survive a settings change.
                'cursors' => $integration->config['cursors'] ?? [],
                'base_url' => $esuite ? rtrim((string) $data['base_url'], '/') : null,
                'price_list_id' => $esuite ? ($data['price_list_id'] ?? null) : null,
                'warehouse_id' => $esuite ? ($data['warehouse_id'] ?? null) : null,
                'invoice_start_id' => $esuite ? ($data['invoice_start_id'] ?? null) : null,
                'endpoint' => $data['provider'] === 'http' ? $data['endpoint'] : null,
                'product_key' => $data['product_key'],
                'per_store' => (bool) ($data['per_store'] ?? false),
                'supports_reservations' => $data['provider'] === 'http' && (bool) ($data['supports_reservations'] ?? false),
                'supports_orders' => $data['provider'] === 'http' && (bool) ($data['supports_orders'] ?? false),
                'supports_credit' => $data['provider'] === 'http' && (bool) ($data['supports_credit'] ?? false),
            ],
            'credentials' => $credentials,
        ])->save();
        $connectors->forget();

        return response()->json(['data' => $this->present($integration->refresh())]);
    }

    /** Asks the connector for the stock of one product, to check that it answers. */
    public function test(Request $request, ConnectorManager $connectors): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $data = $request->validate(['key' => ['required', 'string', 'max:160']]);
        try {
            $availability = $connectors->inventory()->availability([$data['key']])[$data['key']] ?? null;
            $price = $connectors->prices()->prices([$data['key']])[$data['key']] ?? null;
        } catch (ConnectorUnavailable $error) {
            return response()->json(['data' => ['ok' => false, 'message' => $error->getMessage()]]);
        }

        return response()->json(['data' => [
            'ok' => true,
            'found' => $availability !== null,
            'quantity' => $availability?->quantity,
            'in_stock' => $availability?->inStock(),
            'price' => $price?->price,
            'list_price' => $price?->listPrice,
            'promotion' => $price?->promotion,
        ]]);
    }

    /** Queues an eSuite pull (catalog, customers and new invoices). */
    public function syncEsuite(Request $request): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $data = $request->validate(['parts' => ['sometimes', 'array'], 'parts.*' => ['string', Rule::in(SyncFromEsuite::PARTS)]]);
        $integration = Integration::query()->first();
        if ($integration === null || $integration->provider !== 'esuite' || ! $integration->isActive() || EsuiteConfig::of($integration) === null) {
            return response()->json(['message' => 'Primero configura y enciende la conexión con eSuite.'], 422);
        }
        SyncFromEsuiteJob::dispatch((int) $integration->tenant_id, array_values($data['parts'] ?? SyncFromEsuite::PARTS));

        return response()->json(['data' => ['queued' => true]], 202);
    }

    public function runs(): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);

        return response()->json(['data' => IntegrationRun::query()->orderByDesc('started_at')->orderByDesc('id')->limit(20)->get()
            ->map(fn (IntegrationRun $run) => [
                'id' => $run->id, 'operation' => $run->operation, 'source' => $run->source, 'started_at' => $run->started_at->toIso8601String(),
                'finished_at' => $run->finished_at?->toIso8601String(), 'read' => $run->read, 'created' => $run->created, 'updated' => $run->updated,
                'failed' => $run->failed, 'errors' => array_slice($run->errors, 0, 5),
            ])]);
    }

    /** @return array<string, mixed> */
    private function present(?Integration $integration): array
    {
        return [
            'provider' => $integration->provider ?? 'snapshot',
            'status' => $integration->status ?? 'active',
            'endpoint' => $integration?->config['endpoint'] ?? null,
            'token_configured' => filled($integration?->credentials['token'] ?? null),
            'base_url' => $integration?->config['base_url'] ?? null,
            'esuite_credentials_configured' => collect(['api_key', 'username', 'password'])->every(fn ($key) => filled($integration?->credentials[$key] ?? null)),
            'price_list_id' => $integration?->config['price_list_id'] ?? null,
            'warehouse_id' => $integration?->config['warehouse_id'] ?? null,
            'invoice_start_id' => $integration?->config['invoice_start_id'] ?? null,
            'last_invoice_id' => $integration?->config['cursors']['last_invoice_id'] ?? null,
            'product_key' => $integration?->productKey() ?? 'sku',
            'per_store' => (bool) ($integration?->config['per_store'] ?? false),
            'supports_reservations' => (bool) ($integration?->config['supports_reservations'] ?? false),
            'supports_orders' => (bool) ($integration?->config['supports_orders'] ?? false),
            'supports_credit' => (bool) ($integration?->config['supports_credit'] ?? false),
            'last_synced_at' => $integration?->last_synced_at?->toIso8601String(),
            'last_error' => $integration?->last_error,
            'inventory_sync_url' => url('/api/v1/inventory/sync'),
        ];
    }
}
