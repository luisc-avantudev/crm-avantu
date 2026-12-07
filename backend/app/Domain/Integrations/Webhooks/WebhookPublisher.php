<?php

namespace App\Domain\Integrations\Webhooks;

use App\Domain\Integrations\Jobs\DeliverWebhook;
use App\Domain\Integrations\Models\WebhookDelivery;
use App\Domain\Integrations\Models\WebhookEndpoint;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Str;

/**
 * Publishes a CRM event to every active endpoint of the current tenant that
 * listens to it. Each endpoint gets its own delivery, sent by a queued job
 * with retries. The body is the same for all of them:
 *
 *   {"id": "<event uuid>", "event": "stock.alert_opened", "created_at": "…", "tenant": "<slug>", "data": {…}}
 */
final class WebhookPublisher
{
    /** Events an endpoint can subscribe to, with their label. */
    public const EVENTS = [
        'orders.ingested' => 'Órdenes sincronizadas',
        'communication.status_changed' => 'Cambio de estado de un mensaje',
        'repurchase_link.clicked' => 'Clic en un enlace de recompra',
        'stock.alert_opened' => 'Alerta de agotado abierta',
        'stock.alert_resolved' => 'Alerta de agotado resuelta',
        'reservation.created' => 'Reserva creada',
        'lead.created' => 'Lead creado',
        'opportunity.won' => 'Oportunidad ganada',
        'opportunity.lost' => 'Oportunidad perdida',
        'quote.accepted' => 'Cotización aceptada',
    ];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  array<string, mixed>  $data
     * @return int deliveries queued
     */
    public function publish(string $event, array $data, ?WebhookEndpoint $only = null): int
    {
        $tenant = $this->context->tenant();
        if ($tenant === null) {
            return 0;
        }
        $endpoints = $only !== null ? collect([$only]) : WebhookEndpoint::query()->where('is_active', true)->get()->filter(fn (WebhookEndpoint $endpoint) => $endpoint->listensTo($event));
        if ($endpoints->isEmpty()) {
            return 0;
        }
        $payload = ['id' => (string) Str::uuid(), 'event' => $event, 'created_at' => now()->toIso8601String(), 'tenant' => $tenant->slug, 'data' => $data];

        foreach ($endpoints as $endpoint) {
            $delivery = WebhookDelivery::query()->create(['webhook_endpoint_id' => $endpoint->id, 'uuid' => (string) Str::uuid(), 'event' => $event, 'payload' => $payload]);
            DeliverWebhook::dispatch($delivery->id)->afterCommit();
        }

        return $endpoints->count();
    }
}
