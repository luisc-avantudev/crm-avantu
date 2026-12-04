<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Feature;

class CommunicationWebhookController extends Controller
{
    public function __invoke(Request $request, string $tenantSlug, TenantContext $context): JsonResponse
    {
        $tenant = Tenant::query()->where('slug', $tenantSlug)->firstOrFail();
        $settings = ($tenant->settings ?? [])['communications'] ?? [];
        $secret = $settings['gateway']['webhook_secret'] ?? null;
        abort_unless(is_string($secret) && $secret !== '', 401);
        $signature = (string) $request->header('X-Webhook-Signature', '');
        $signature = preg_replace('/^sha256=/', '', $signature) ?? $signature;
        abort_unless(hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature), 401);
        $data = $request->validate(['message_id' => ['required', 'integer', 'min:1'], 'provider_message_id' => ['nullable', 'string', 'max:180'], 'status' => ['required', 'in:delivered,replied,failed'], 'reply' => ['sometimes', 'nullable', 'string', 'max:10000']]);

        return $context->run($tenant, function () use ($data): JsonResponse {
            abort_unless(Feature::active('b2c'), 404);
            $message = CommunicationMessage::query()->findOrFail($data['message_id']);
            if (isset($data['provider_message_id']) && $message->provider_message_id !== null) {
                abort_unless(hash_equals($message->provider_message_id, $data['provider_message_id']), 404);
            }
            $metadata = $message->metadata ?? [];
            if (isset($data['reply'])) {
                $metadata['reply'] = $data['reply'];
            }$metadata['webhook_received_at'] = now()->toIso8601String();
            $message->update(['status' => $data['status'], 'metadata' => $metadata, 'error' => $data['status'] === 'failed' ? ($data['reply'] ?? 'El proveedor reportó un fallo.') : null]);

            return response()->json(['message' => 'accepted']);
        });
    }
}
