<?php

namespace App\Domain\Integrations\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Http\Requests\WebhookEndpointRequest;
use App\Domain\Integrations\Http\Resources\WebhookDeliveryResource;
use App\Domain\Integrations\Http\Resources\WebhookEndpointResource;
use App\Domain\Integrations\Jobs\DeliverWebhook;
use App\Domain\Integrations\Models\WebhookDelivery;
use App\Domain\Integrations\Models\WebhookEndpoint;
use App\Domain\Integrations\Webhooks\WebhookPublisher;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Outgoing webhooks: the tenant's URLs that receive CRM events. The signing
 * secret is shown only when it is created or rotated.
 *
 * @tags API pública
 */
class WebhookEndpointController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);

        return response()->json([
            'data' => WebhookEndpointResource::collection(WebhookEndpoint::query()->orderBy('id')->get()),
            'events' => collect(WebhookPublisher::EVENTS)->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])->values(),
        ]);
    }

    public function store(WebhookEndpointRequest $request): JsonResponse
    {
        $secret = 'whsec_'.Str::random(48);
        $endpoint = WebhookEndpoint::query()->create([...$request->validated(), 'secret' => $secret]);

        return response()->json(['data' => (new WebhookEndpointResource($endpoint))->toArray($request), 'secret' => $secret], 201);
    }

    public function update(WebhookEndpointRequest $request, int $endpoint): WebhookEndpointResource
    {
        $record = WebhookEndpoint::query()->findOrFail($endpoint);
        $data = $request->validated();
        if (($data['is_active'] ?? false) && ! $record->is_active) {
            $data['consecutive_failures'] = 0;
        }
        $record->update($data);

        return new WebhookEndpointResource($record);
    }

    public function destroy(int $endpoint): Response
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        WebhookEndpoint::query()->findOrFail($endpoint)->delete();

        return response()->noContent();
    }

    public function rotateSecret(int $endpoint): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $record = WebhookEndpoint::query()->findOrFail($endpoint);
        $secret = 'whsec_'.Str::random(48);
        $record->update(['secret' => $secret]);

        return response()->json(['data' => ['secret' => $secret]]);
    }

    /** Sends a "ping" event to this endpoint only. */
    public function test(int $endpoint, WebhookPublisher $webhooks): JsonResponse
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $record = WebhookEndpoint::query()->findOrFail($endpoint);
        if (! $record->is_active) {
            throw ValidationException::withMessages(['endpoint' => 'Activa el destino antes de probarlo.']);
        }
        $webhooks->publish('ping', ['message' => 'Prueba de webhook desde el CRM.'], $record);
        $delivery = WebhookDelivery::query()->where('webhook_endpoint_id', $record->id)->latest('id')->first();

        return response()->json(['data' => $delivery === null ? null : (new WebhookDeliveryResource($delivery))->toArray(request())]);
    }

    public function deliveries(int $endpoint): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $record = WebhookEndpoint::query()->findOrFail($endpoint);

        return WebhookDeliveryResource::collection(WebhookDelivery::query()->where('webhook_endpoint_id', $record->id)->orderByDesc('id')->limit(50)->get());
    }

    public function retry(int $delivery): WebhookDeliveryResource
    {
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $record = WebhookDelivery::query()->with('endpoint')->findOrFail($delivery);
        if ($record->status !== 'failed' || $record->endpoint === null || ! $record->endpoint->is_active) {
            throw ValidationException::withMessages(['delivery' => 'Solo se reintentan entregas fallidas de destinos activos.']);
        }
        $record->update(['status' => 'pending', 'attempts' => 0, 'error' => null]);
        DeliverWebhook::dispatch($record->id);

        return new WebhookDeliveryResource($record->refresh());
    }
}
