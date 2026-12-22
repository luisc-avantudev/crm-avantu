<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\WhatsApp\ConversationAccounts;
use App\Domain\Communications\WhatsApp\ConversationProvider;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * WhatsApp conversations of the company's provider: read live from Chatwoot, or
 * stored in the CRM when they go through Bridge. Only the inbox or line chosen by
 * the platform administrator is reachable.
 *
 * @tags Conversaciones
 */
class ConversationController extends Controller
{
    /** One page of conversations, most recent first, each with its CRM account when the phone matches. */
    public function index(Request $request, TenantContext $context): JsonResponse
    {
        $provider = $this->provider($context);
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'pending', 'snoozed', 'resolved', 'all'])],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $result = $provider->conversations($data['status'] ?? 'open', $data['search'] ?? null, (int) ($data['page'] ?? 1));

        return response()->json([
            'data' => ConversationAccounts::attach($result['items']),
            'meta' => ['total' => $result['total'], 'has_more' => $result['has_more'], ...$provider->describe()],
        ]);
    }

    /** The latest messages of a conversation, or the ones before `before`, oldest first. */
    public function messages(Request $request, TenantContext $context, int $conversation): JsonResponse
    {
        $provider = $this->provider($context);
        $data = $request->validate(['before' => ['nullable', 'integer', 'min:1']]);
        $found = $provider->conversation($conversation);
        $messages = $provider->messages($conversation, isset($data['before']) ? (int) $data['before'] : null);

        return response()->json([
            'data' => $messages['items'],
            'meta' => ['has_more' => $messages['has_more'], 'conversation' => ConversationAccounts::attach([$found])[0]],
        ]);
    }

    /** Replies to the customer with text. */
    public function reply(Request $request, TenantContext $context, #[CurrentUser] User $user, int $conversation): JsonResponse
    {
        $provider = $this->provider($context, manage: true);
        $data = $request->validate(['content' => ['required', 'string', 'max:4096']], [], ['content' => 'mensaje']);
        $found = $provider->conversation($conversation);
        abort_unless($found['can_reply'], 422, 'Pasaron más de 24 horas desde el último mensaje del cliente. WhatsApp solo permite escribirle con una plantilla aprobada.');

        $message = $provider->send($conversation, $data['content'], $user);
        // Chatwoot only knows the token's owner, so the audit log keeps who really wrote.
        activity('conversations')->causedBy($user)->event('whatsapp_reply')
            ->withProperties(['conversation_id' => $conversation, 'message_id' => $message['id']])
            ->log('Respuesta de WhatsApp enviada desde el CRM');

        return response()->json(['data' => $message], 201);
    }

    private function provider(TenantContext $context, bool $manage = false): ConversationProvider
    {
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);

        return ConversationProvider::of($context->getOrFail()) ?? abort(404, 'La empresa no tiene un proveedor de WhatsApp conectado.');
    }
}
