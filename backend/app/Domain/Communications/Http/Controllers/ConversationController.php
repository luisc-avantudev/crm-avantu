<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Http\Requests\AgentPerformanceRequest;
use App\Domain\Communications\WhatsApp\ConversationAccounts;
use App\Domain\Communications\WhatsApp\ConversationProvider;
use App\Domain\Communications\WhatsApp\OutgoingFile;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Closure;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
    public function index(Request $request, TenantContext $context, #[CurrentUser] User $user): JsonResponse
    {
        $provider = $this->provider($context);
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'pending', 'snoozed', 'resolved', 'all'])],
            'search' => ['nullable', 'string', 'max:100'],
            'assigned' => ['nullable', Rule::in(['any', 'none', 'me'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $result = $provider->conversations($data['status'] ?? 'open', $data['search'] ?? null, (int) ($data['page'] ?? 1), $data['assigned'] ?? null, $user);

        return response()->json([
            'data' => ConversationAccounts::attach($result['items']),
            'meta' => ['total' => $result['total'], 'has_more' => $result['has_more'], 'counts' => $result['counts'], ...$provider->describe()],
        ]);
    }

    /** Opens the conversation with a number to write first to a customer (only when conversations go through Bridge). Nothing is sent. */
    public function store(Request $request, TenantContext $context): JsonResponse
    {
        $provider = $this->provider($context, manage: true);
        $data = $request->validate(['phone' => ['required', 'string', 'max:40']], [], ['phone' => 'celular']);

        return response()->json(['data' => ConversationAccounts::attach([$provider->start($data['phone'])])[0]]);
    }

    /** What each agent answered in a period and what they have open now (only when conversations go through Bridge). */
    public function performance(AgentPerformanceRequest $request, TenantContext $context): JsonResponse
    {
        $result = $this->provider($context)->performance($request->from(), $request->until());

        return response()->json(['data' => $result['agents'], 'meta' => ['totals' => $result['totals']]]);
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
        self::requireOpenWindow($found);

        $message = $provider->send($conversation, $data['content'], $user);
        // Chatwoot only knows the token's owner, so the audit log keeps who really wrote.
        activity('conversations')->causedBy($user)->event('whatsapp_reply')
            ->withProperties(['conversation_id' => $conversation, 'message_id' => $message['id']])
            ->log('Respuesta de WhatsApp enviada desde el CRM');

        return response()->json(['data' => $message], 201);
    }

    /** Resolves or reopens a conversation, or changes who answers it (only when conversations go through Bridge). */
    public function update(Request $request, TenantContext $context, #[CurrentUser] User $user, int $conversation): JsonResponse
    {
        $provider = $this->provider($context, manage: true);
        /** @var array{status?: string, assigned_to?: int|null} $data */
        $data = $request->validate([
            'status' => ['sometimes', 'required', Rule::in(['open', 'resolved'])],
            'assigned_to' => ['sometimes', 'nullable', 'integer', Rule::exists('tenant_user', 'user_id')->where('tenant_id', $context->id())->whereNull('deactivated_at')],
        ], [], ['status' => 'estado', 'assigned_to' => 'agente']);
        abort_if($data === [], 422, 'No hay nada que cambiar.');
        $updated = $provider->update($conversation, $data);
        activity('conversations')->causedBy($user)->event('whatsapp_conversation_updated')
            ->withProperties(['conversation_id' => $conversation, ...$data])
            ->log('Conversación de WhatsApp actualizada');

        return response()->json(['data' => ConversationAccounts::attach([$updated])[0]]);
    }

    /** Approved templates to write to this customer, with their variables filled from the CRM. */
    public function templates(TenantContext $context, int $conversation): JsonResponse
    {
        $provider = $this->provider($context, manage: true);
        $result = $provider->templates(ConversationAccounts::attach([$provider->conversation($conversation)])[0]);

        return response()->json(['data' => $result['items'], 'meta' => ['hidden' => $result['hidden']]]);
    }

    /** Writes to the customer with an approved template, the only way after 24 hours without a message from them. */
    public function sendTemplate(Request $request, TenantContext $context, #[CurrentUser] User $user, int $conversation): JsonResponse
    {
        $provider = $this->provider($context, manage: true);
        $data = $request->validate([
            'template_id' => ['required', 'string', 'regex:/^[0-9]{1,40}$/'],
            'values' => ['present', 'array', 'max:50'],
            'values.*' => ['nullable', 'string', 'max:1024'],
        ], [], ['template_id' => 'plantilla', 'values.*' => 'texto']);
        $message = $provider->sendTemplate($conversation, $data['template_id'], array_map(strval(...), $data['values']), $user);
        activity('conversations')->causedBy($user)->event('whatsapp_template')
            ->withProperties(['conversation_id' => $conversation, 'message_id' => $message['id'], 'template_id' => $data['template_id']])
            ->log('Plantilla de WhatsApp enviada desde una conversación');

        return response()->json(['data' => $message], 201);
    }

    /** Sends the customer an image, document, audio or video, with an optional text. It leaves in the background. */
    public function sendFile(Request $request, TenantContext $context, #[CurrentUser] User $user, int $conversation): JsonResponse
    {
        $provider = $this->provider($context, manage: true);
        $request->validate([
            'file' => ['bail', 'required', 'file', function (string $attribute, mixed $value, Closure $fail): void {
                if ($value instanceof UploadedFile && ($problem = OutgoingFile::problem($value)) !== null) {
                    $fail($problem);
                }
            }],
            'caption' => ['nullable', 'string', 'max:1024'],
        ], [], ['file' => 'archivo', 'caption' => 'texto']);
        self::requireOpenWindow($provider->conversation($conversation));

        /** @var UploadedFile $upload */
        $upload = $request->file('file');
        $file = OutgoingFile::from($upload);
        $caption = $request->string('caption')->trim()->toString();
        if ($file->kind === 'audio' && $caption !== '') {
            throw ValidationException::withMessages(['caption' => 'WhatsApp no permite texto junto a un audio. Envíalo en otro mensaje.']);
        }
        $message = $provider->sendFile($conversation, $file, $caption === '' ? null : $caption, $user);
        activity('conversations')->causedBy($user)->event('whatsapp_file')
            ->withProperties(['conversation_id' => $conversation, 'message_id' => $message['id'], 'type' => $file->kind])
            ->log('Archivo de WhatsApp enviado desde el CRM');

        return response()->json(['data' => $message], 201);
    }

    /** @param array<string, mixed> $conversation */
    private static function requireOpenWindow(array $conversation): void
    {
        abort_unless($conversation['can_reply'], 422, 'Pasaron más de 24 horas desde el último mensaje del cliente. WhatsApp solo permite escribirle con una plantilla aprobada.');
    }

    private function provider(TenantContext $context, bool $manage = false): ConversationProvider
    {
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);

        return ConversationProvider::of($context->getOrFail()) ?? abort(404, 'La empresa no tiene un proveedor de WhatsApp conectado.');
    }
}
