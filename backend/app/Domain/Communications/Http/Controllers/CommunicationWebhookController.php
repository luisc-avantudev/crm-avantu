<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Pennant\Feature;

/**
 * Delivery receipts, replies and opt-outs from the tenant's relay, signed with
 * X-Webhook-Signature: sha256=HMAC-SHA256(raw body, tenant webhook secret).
 *
 * @tags Comunicaciones
 */
class CommunicationWebhookController extends Controller
{
    /** Later states never go back to earlier ones (a late "delivered" after a reply is ignored). */
    private const RANK = ['queued' => 0, 'sent' => 1, 'failed' => 1, 'delivered' => 2, 'replied' => 3];

    public function __invoke(Request $request, string $tenantSlug, TenantContext $context): JsonResponse
    {
        $tenant = Tenant::query()->where('slug', $tenantSlug)->firstOrFail();
        $secret = CommunicationSettings::of($tenant)->webhookSecret();
        $signature = preg_replace('/^sha256=/', '', (string) $request->header('X-Webhook-Signature', '')) ?? '';
        abort_unless($secret !== null && hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature), 401);

        $data = $request->validate([
            'message_id' => ['required', 'integer', 'min:1'],
            'provider_message_id' => ['nullable', 'string', 'max:180'],
            'status' => ['required', 'in:delivered,replied,failed,opted_out'],
            'reply' => ['sometimes', 'nullable', 'string', 'max:10000'],
        ]);

        return $context->run($tenant, function () use ($data): JsonResponse {
            abort_unless(Feature::active('b2c'), 404);
            $message = CommunicationMessage::query()->whereKey($data['message_id'])->firstOrFail();
            if (isset($data['provider_message_id']) && $message->provider_message_id !== null) {
                abort_unless(hash_equals($message->provider_message_id, $data['provider_message_id']), 404);
            }

            $metadata = [...$message->metadata, 'webhook_received_at' => now()->toIso8601String()];
            if (isset($data['reply'])) {
                $metadata['reply'] = $data['reply'];
            }

            if ($data['status'] === 'opted_out') {
                // The contact asked to stop receiving messages on this channel: consent is withdrawn at once.
                ContactCommunicationPreference::query()->where('contact_id', $message->contact_id)->where('channel', $message->channel)
                    ->update(['consent_status' => 'withdrawn', 'is_allowed' => false, 'consented_at' => now(), 'consent_source' => 'Baja solicitada por el contacto']);
                $message->update(['metadata' => [...$metadata, 'opted_out' => true]]);

                return response()->json(['message' => 'accepted']);
            }

            $current = self::RANK[$message->status] ?? 0;
            $changes = ['metadata' => $metadata];
            if (self::RANK[$data['status']] >= $current) {
                $changes['status'] = $data['status'];
                $changes['error'] = $data['status'] === 'failed' ? ($data['reply'] ?? 'El proveedor reportó un fallo.') : null;
            }
            $message->update($changes);

            return response()->json(['message' => 'accepted']);
        });
    }
}
