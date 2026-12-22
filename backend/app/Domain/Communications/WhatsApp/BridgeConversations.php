<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\WhatsAppConversation;
use App\Domain\Communications\Models\WhatsAppMessage;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Conversations of the company's Bridge line, stored in the CRM. Replies go out through Bridge. */
final class BridgeConversations extends ConversationProvider
{
    private const CONVERSATIONS_PER_PAGE = 25;

    private const MESSAGES_PER_PAGE = 30;

    public function __construct(private readonly Tenant $tenant, private readonly BridgeLine $line) {}

    /** A search looks in every status, like Chatwoot's. */
    public function conversations(string $status, ?string $search, int $page): array
    {
        $query = $this->query();
        if ($search !== null && $search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn (Builder $where) => $where->where('contact_name', 'ilike', $like)->orWhere('contact_id', 'like', $like)
                ->orWhereHas('messages', fn (Builder $messages) => $messages->where('body', 'ilike', $like)));
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }
        $result = $query->orderByRaw('last_message_at desc nulls last')->orderByDesc('id')->paginate(self::CONVERSATIONS_PER_PAGE, page: $page);

        return [
            'items' => array_values(array_map(self::row(...), $result->items())),
            'total' => $result->total(),
            'has_more' => $result->hasMorePages(),
        ];
    }

    public function conversation(int $id): array
    {
        return self::row($this->find($id));
    }

    /** Reading the latest messages marks the conversation as read. */
    public function messages(int $id, ?int $before): array
    {
        $conversation = $this->find($id);
        $rows = $conversation->messages()->with('sender:id,name')->when($before !== null, fn (Builder $query) => $query->where('id', '<', $before))
            ->orderByDesc('id')->limit(self::MESSAGES_PER_PAGE + 1)->get();
        if ($before === null && $conversation->unread_count > 0) {
            WhatsAppConversation::query()->whereKey($conversation->id)->update(['unread_count' => 0]);
        }

        return [
            'items' => array_values($rows->take(self::MESSAGES_PER_PAGE)->reverse()->map(self::message(...))->all()),
            'has_more' => $rows->count() > self::MESSAGES_PER_PAGE,
        ];
    }

    /**
     * The message is saved before asking Bridge, so a status that arrives at once
     * finds it. If Bridge refuses it, or does not answer, it stays as not delivered.
     */
    public function send(int $id, string $content, User $author): array
    {
        $message = DB::transaction(function () use ($id, $content, $author): WhatsAppMessage {
            $conversation = $this->query()->lockForUpdate()->findOrFail($id);
            $message = $conversation->messages()->create([
                'sent_by' => $author->id, 'direction' => 'outgoing', 'type' => 'text', 'body' => $content, 'status' => 'queued', 'occurred_at' => now(),
            ]);
            $conversation->showLast($message);
            $conversation->save();

            return $message;
        });
        try {
            $response = BridgeClient::forSettings(BridgeSettings::of($this->tenant))->post('/messages', [
                'phone_number_id' => $this->line->id,
                'to' => $this->find($id)->contact_id,
                'dispatch_to_integrations' => false,
                'message' => ['type' => 'text', 'biz_opaque_callback_data' => IngestBridgeEvent::CALLBACK_PREFIX.$message->id, 'text' => ['body' => $content]],
            ]);
        } catch (BridgeError $error) {
            $message->refresh();
            $message->advanceTo('failed', $error->httpStatus === 502 ? 'Bridge no confirmó el envío. Puede que sí haya llegado: revísalo antes de repetirlo.' : $error->getMessage());
            $message->save();

            throw $error;
        }
        $bridgeId = $response['item']['id'] ?? $response['id'] ?? null;
        $message->refresh();
        $message->bridge_message_id = is_string($bridgeId) ? mb_substr($bridgeId, 0, 60) : null;
        $message->save();

        return self::message($message->load('sender:id,name'));
    }

    public function describe(): array
    {
        return ['provider' => WhatsAppSettings::BRIDGE, 'inbox_name' => $this->line->name, 'phone' => $this->line->phone, 'chatwoot_url' => null];
    }

    private function find(int $id): WhatsAppConversation
    {
        return $this->query()->findOrFail($id);
    }

    /** @return Builder<WhatsAppConversation> */
    private function query(): Builder
    {
        return WhatsAppConversation::query()->where('phone_number_id', $this->line->id);
    }

    /** @return array<string, mixed> */
    private static function row(WhatsAppConversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'status' => $conversation->status,
            'contact_name' => $conversation->contact_name,
            'contact_phone' => $conversation->phone(),
            'assignee' => null,
            'unread_count' => $conversation->unread_count,
            'can_reply' => $conversation->canReply(),
            'last_activity_at' => $conversation->last_message_at?->toIso8601String(),
            'last_message' => $conversation->last_message_direction === null ? null : [
                'content' => (string) $conversation->last_message_preview,
                'direction' => $conversation->last_message_direction,
                'has_attachments' => $conversation->last_message_has_attachments,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function message(WhatsAppMessage $message): array
    {
        return [
            'id' => $message->id,
            'content' => $message->body,
            'direction' => $message->direction,
            'private' => false,
            'status' => $message->status,
            'error' => $message->error,
            'sender' => $message->sender?->name,
            'created_at' => $message->occurred_at->toIso8601String(),
            // Bridge has no way to download a file yet, so there is no address to open it.
            'attachments' => $message->hasFile() ? [['type' => $message->type, 'url' => null]] : [],
        ];
    }
}
