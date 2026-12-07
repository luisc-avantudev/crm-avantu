<?php

namespace App\Domain\Integrations\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Integrations\Http\Requests\UpdateConnectorRequest;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\Models\IntegrationRun;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The tenant's inventory and price connector. The token is stored encrypted
 * and never returned.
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
        if (filled($data['token'] ?? null)) {
            $credentials['token'] = $data['token'];
        }
        $integration->fill([
            'provider' => $data['provider'],
            'status' => $data['status'],
            'config' => [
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
