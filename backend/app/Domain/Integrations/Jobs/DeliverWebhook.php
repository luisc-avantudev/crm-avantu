<?php

namespace App\Domain\Integrations\Jobs;

use App\Domain\Integrations\Models\WebhookDelivery;
use App\Domain\Integrations\Models\WebhookEndpoint;
use App\Domain\Integrations\Support\SafeUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends one webhook delivery, signed so the receiver can check it came from the CRM:
 *
 *   X-Webhook-Signature: sha256=HMAC-SHA256("{X-Webhook-Timestamp}.{raw body}", endpoint secret)
 *
 * A 2xx answer delivers it. Otherwise it is retried with backoff; after the
 * last attempt it fails, and an endpoint that fails too many times in a row
 * is turned off. The tenant context comes from the job payload.
 */
class DeliverWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const ATTEMPTS = 5;

    /** Seconds before each retry. */
    public const BACKOFF = [60, 300, 900, 3600];

    public function __construct(public readonly int $deliveryId) {}

    public function handle(): void
    {
        $delivery = WebhookDelivery::query()->with('endpoint')->find($this->deliveryId);
        if ($delivery === null || $delivery->status !== 'pending') {
            return;
        }
        $endpoint = $delivery->endpoint;
        if ($endpoint === null || ! $endpoint->is_active) {
            $delivery->update(['status' => 'failed', 'error' => 'El destino está desactivado.']);

            return;
        }
        $attempt = $delivery->attempts + 1;
        $problem = SafeUrl::problem($endpoint->url);
        if ($problem !== null) {
            $this->failed($delivery, $endpoint, $attempt, null, $problem, final: true);

            return;
        }

        $body = (string) json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) now()->getTimestamp();
        try {
            $response = Http::withHeaders([
                'X-Webhook-Id' => $delivery->uuid,
                'X-Webhook-Event' => $delivery->event,
                'X-Webhook-Timestamp' => $timestamp,
                'X-Webhook-Signature' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $endpoint->secret),
                'User-Agent' => 'CRM-Avantu-Webhooks/1.0',
            ])->withBody($body, 'application/json')->timeout(10)->withoutRedirecting()->post($endpoint->url);
        } catch (Throwable $error) {
            $this->failed($delivery, $endpoint, $attempt, null, $error->getMessage());

            return;
        }

        if ($response->successful()) {
            $delivery->update(['status' => 'delivered', 'attempts' => $attempt, 'response_status' => $response->status(), 'error' => null, 'delivered_at' => now()]);
            $endpoint->update(['consecutive_failures' => 0, 'last_delivery_at' => now()]);

            return;
        }
        $this->failed($delivery, $endpoint, $attempt, $response->status(), 'El destino respondió '.$response->status().'.');
    }

    private function failed(WebhookDelivery $delivery, WebhookEndpoint $endpoint, int $attempt, ?int $status, string $error, bool $final = false): void
    {
        $final = $final || $attempt >= self::ATTEMPTS;
        $delivery->update(['status' => $final ? 'failed' : 'pending', 'attempts' => $attempt, 'response_status' => $status, 'error' => mb_substr($error, 0, 2000)]);
        if (! $final) {
            // Retried by a new job, so the sync queue (tests, local) does not block on the backoff.
            self::dispatch($delivery->id)->delay(now()->addSeconds(self::BACKOFF[$attempt - 1] ?? 3600));

            return;
        }
        $failures = $endpoint->consecutive_failures + 1;
        $endpoint->update(['consecutive_failures' => $failures, 'is_active' => $failures < WebhookEndpoint::MAX_FAILURES && $endpoint->is_active]);
    }
}
