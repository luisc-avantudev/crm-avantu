<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\WhatsApp\ChatwootClient;
use App\Domain\Communications\WhatsApp\ConversationAccounts;
use App\Domain\Communications\WhatsApp\WhatsAppSettings;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * WhatsApp conversations of the company's provider. They are read live from
 * Chatwoot and not stored in the CRM. Only the inbox chosen by the platform
 * administrator is reachable, even if the token can see others.
 *
 * @tags Conversaciones
 */
class ConversationController extends Controller
{
    /** One page of conversations, most recent first, each with its CRM account when the phone matches. */
    public function index(Request $request, TenantContext $context): JsonResponse
    {
        $settings = $this->settings($context);
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'pending', 'snoozed', 'resolved', 'all'])],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $result = ChatwootClient::forSettings($settings)
            ->conversations($settings->inboxId, $data['status'] ?? 'open', $data['search'] ?? null, (int) ($data['page'] ?? 1));

        return response()->json([
            'data' => ConversationAccounts::attach($result['items']),
            'meta' => [
                'total' => $result['total'],
                'has_more' => $result['has_more'],
                'inbox_name' => $settings->inboxName,
                'phone' => $settings->phone,
                'chatwoot_url' => "{$settings->baseUrl}/app/accounts/{$settings->accountId}/inbox/{$settings->inboxId}",
            ],
        ]);
    }

    /** The latest messages of a conversation, or the ones before `before`, oldest first. */
    public function messages(Request $request, TenantContext $context, int $conversation): JsonResponse
    {
        $settings = $this->settings($context);
        $data = $request->validate(['before' => ['nullable', 'integer', 'min:1']]);
        $client = ChatwootClient::forSettings($settings);
        $found = $client->conversationIn($settings->inboxId, $conversation);
        $messages = $client->messages($conversation, isset($data['before']) ? (int) $data['before'] : null);

        return response()->json([
            'data' => $messages['items'],
            'meta' => ['has_more' => $messages['has_more'], 'conversation' => ConversationAccounts::attach([$found])[0]],
        ]);
    }

    /** Replies to the customer. Chatwoot shows it as sent by the user who owns the token. */
    public function reply(Request $request, TenantContext $context, int $conversation): JsonResponse
    {
        $settings = $this->settings($context, manage: true);
        $data = $request->validate(['content' => ['required', 'string', 'max:4096']], [], ['content' => 'mensaje']);
        $client = ChatwootClient::forSettings($settings);
        $found = $client->conversationIn($settings->inboxId, $conversation);
        abort_unless($found['can_reply'], 422, 'Pasaron más de 24 horas desde el último mensaje del cliente. WhatsApp solo permite escribirle con una plantilla aprobada.');

        $message = $client->send($conversation, $data['content']);
        // Chatwoot only knows the token's owner, so the audit log keeps who really wrote.
        activity('conversations')->causedBy($request->user())->event('whatsapp_reply')
            ->withProperties(['conversation_id' => $conversation, 'message_id' => $message['id']])
            ->log('Respuesta de WhatsApp enviada desde el CRM');

        return response()->json(['data' => $message], 201);
    }

    private function settings(TenantContext $context, bool $manage = false): WhatsAppSettings
    {
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);

        return WhatsAppSettings::of($context->getOrFail()) ?? abort(404, 'La empresa no tiene un proveedor de WhatsApp conectado.');
    }
}
