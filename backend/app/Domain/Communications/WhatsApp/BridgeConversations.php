<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Communications\Audience\Addresses;
use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Bridge\BridgeMessages;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Bridge\WhatsAppTemplate;
use App\Domain\Communications\Jobs\SendWhatsAppFile;
use App\Domain\Communications\Models\WhatsAppConversation;
use App\Domain\Communications\Models\WhatsAppMessage;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Conversations of the company's Bridge line, stored in the CRM. Replies go out through Bridge. */
final class BridgeConversations extends ConversationProvider
{
    private const CONVERSATIONS_PER_PAGE = 25;

    private const MESSAGES_PER_PAGE = 30;

    public function __construct(private readonly Tenant $tenant, private readonly BridgeLine $line) {}

    /** A search looks in every status, like Chatwoot's. */
    public function conversations(string $status, ?string $search, int $page, ?string $assigned = null, ?User $viewer = null): array
    {
        // Without messages it was only opened to write first, and nothing was sent.
        $query = $this->query()->with('assignee:id,name')->whereNotNull('last_message_at');
        if ($search !== null && $search !== '') {
            $like = '%'.addcslashes($search, '\\%_').'%';
            $query->where(fn (Builder $where) => $where->where('contact_name', 'ilike', $like)->orWhere('contact_id', 'like', $like)
                ->orWhereHas('messages', fn (Builder $messages) => $messages->where('body', 'ilike', $like)));
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }
        $all = (clone $query)->count();
        $none = (clone $query)->whereNull('assigned_to')->count();
        match ($assigned) {
            'any' => $query->whereNotNull('assigned_to'),
            'me' => $query->where('assigned_to', $viewer?->id),
            'none' => $query->whereNull('assigned_to'),
            default => null,
        };
        $result = $query->orderByRaw('last_message_at desc nulls last')->orderByDesc('id')->paginate(self::CONVERSATIONS_PER_PAGE, page: $page);

        return [
            'items' => array_values(array_map(self::row(...), $result->items())),
            'total' => $result->total(),
            'has_more' => $result->hasMorePages(),
            'counts' => ['all' => $all, 'assigned' => $all - $none, 'none' => $none],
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

    public function send(int $id, string $content, User $author): array
    {
        return $this->deliver($id, $author, 'text', $content, ['type' => 'text', 'text' => ['body' => $content]]);
    }

    public function update(int $id, array $changes): array
    {
        $conversation = $this->find($id);
        $conversation->fill($changes)->save();

        return self::row($conversation->load('assignee:id,name'));
    }

    public function start(string $phone): array
    {
        $number = Addresses::phone($phone)
            ?? throw ValidationException::withMessages(['phone' => 'Escribe un celular válido. Si es de otro país, empieza con + y el indicativo.']);
        if ($number === Addresses::phone($this->line->phone)) {
            throw ValidationException::withMessages(['phone' => 'Este es el número de WhatsApp de la empresa.']);
        }
        self::refuseOptedOut($number);
        $conversation = $this->query()->createOrFirst(['phone_number_id' => $this->line->id, 'contact_id' => ltrim($number, '+')]);
        if ($conversation->contact_name === null) {
            $account = ConversationAccounts::attach([self::row($conversation)])[0]['account'];
            $conversation->contact_name = $account === null ? null : mb_substr($account['name'], 0, 191);
            $conversation->save();
        }

        return self::row($conversation->load('assignee:id,name'));
    }

    public function performance(CarbonImmutable $from, CarbonImmutable $until): array
    {
        return (new AgentPerformance($this->tenant, $this->line))->between($from, $until);
    }

    public function templates(array $conversation): array
    {
        self::refuseOptedOut($conversation['contact_phone']);

        return app(ReplyTemplates::class)->for($this->tenant, $this->line->id, $conversation);
    }

    /** The template is read again from Bridge: it may have changed or been paused since the agent chose it. */
    public function sendTemplate(int $id, string $templateId, array $values, User $author): array
    {
        self::refuseOptedOut($this->find($id)->phone());
        $template = ReplyTemplates::find($this->client(), $this->line->id, $templateId)
            ?? throw ValidationException::withMessages(['template_id' => 'Esta plantilla ya no se puede enviar. Elige otra.']);
        $clean = [];
        foreach ($template['variables'] as $name) {
            $clean[$name] = WhatsAppTemplate::parameter($values[$name] ?? '');
            if ($clean[$name] === '') {
                throw ValidationException::withMessages(["values.{$name}" => "Escribe el texto de {$name}: WhatsApp no acepta variables vacías."]);
            }
        }

        return $this->deliver($id, $author, 'template', ReplyTemplates::text($template, $clean), [
            'type' => 'template',
            'template' => [
                'name' => $template['name'],
                'language' => ['code' => $template['language']],
                'components' => BridgeMessages::components(['header_text' => $template['header']['text'], 'body' => $template['body']], $clean),
            ],
        ]);
    }

    /** The file is loaded into Meta by Bridge in the background; SendWhatsAppFile sends the message when it is ready. */
    public function sendFile(int $id, OutgoingFile $file, ?string $caption, User $author): array
    {
        $this->find($id);
        $json = $this->client()->upload('/media', ['phone_number_id' => $this->line->id], $file->contents, $file->name);
        $job = WhatsAppTemplate::job((array) ($json['item'] ?? $json['job'] ?? $json));
        if ($job['id'] === '') {
            throw new BridgeError('Bridge no confirmó la carga del archivo. Intenta de nuevo.', 502);
        }
        [$message] = $this->save($id, $author, $file->kind, $caption, ['filename' => $file->name]);
        SendWhatsAppFile::dispatch($message->id, $job['id'])->afterCommit();

        return self::message($message->load('sender:id,name'));
    }

    /** @return bool false while Bridge is still loading the file */
    public function sendUploaded(WhatsAppMessage $message, string $jobId): bool
    {
        $json = $this->client()->get('/meta-management-jobs/'.rawurlencode($jobId));
        $item = (array) ($json['item'] ?? $json['data'] ?? $json);
        $job = WhatsAppTemplate::job($item);
        $mediaId = $item['result']['media']['id'] ?? $item['result']['id'] ?? null;
        if (! is_scalar($mediaId) || (string) $mediaId === '') {
            if (in_array($job['status'], ['failed', 'error', 'rejected', 'cancelled', 'succeeded', 'completed'], true)) {
                throw new BridgeError('Meta no aceptó el archivo.'.($job['error'] === null ? '' : " ({$job['error']})"), 422);
            }

            return false;
        }
        // Claimed first: if the worker dies while Bridge answers, the file is not sent twice.
        $claimed = WhatsAppMessage::query()->whereKey($message->id)->whereNull('media->id')
            ->update(['media' => json_encode([...($message->media ?? []), 'id' => (string) $mediaId])]);
        if ($claimed === 0) {
            throw new BridgeError('No se supo si el archivo salió. Revísalo antes de repetirlo.', 502);
        }
        $this->post($message, $message->conversation()->firstOrFail()->contact_id, OutgoingFile::payload($message->type, (string) $mediaId, $message->body, self::fileName($message)));

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload  the message as Bridge takes it
     * @return array<string, mixed>
     */
    private function deliver(int $id, User $author, string $type, string $body, array $payload): array
    {
        [$message, $contactId] = $this->save($id, $author, $type, $body);

        return $this->post($message, $contactId, $payload);
    }

    /**
     * The message is saved before asking Bridge, so a status that arrives at once finds it.
     *
     * @param  array<string, scalar>|null  $media
     * @return array{WhatsAppMessage, string} the message and who it is for
     */
    private function save(int $id, User $author, string $type, ?string $body, ?array $media = null): array
    {
        return DB::transaction(function () use ($id, $author, $type, $body, $media): array {
            $conversation = $this->query()->lockForUpdate()->findOrFail($id);
            $message = $conversation->messages()->create([
                'sent_by' => $author->id, 'direction' => 'outgoing', 'type' => $type, 'body' => $body, 'media' => $media, 'status' => 'queued', 'occurred_at' => now(),
            ]);
            // Whoever writes first to a customer answers them; otherwise agents are assigned by hand.
            if ($conversation->last_message_at === null) {
                $conversation->assigned_to ??= $author->id;
            }
            $conversation->showLast($message);
            $conversation->save();

            return [$message, $conversation->contact_id];
        });
    }

    /**
     * If Bridge refuses it, or does not answer, the message stays as not delivered.
     *
     * @param  array<string, mixed>  $payload  the message as Bridge takes it
     * @return array<string, mixed>
     */
    private function post(WhatsAppMessage $message, string $contactId, array $payload): array
    {
        try {
            $response = $this->client()->post('/messages', [
                'phone_number_id' => $this->line->id,
                'to' => $contactId,
                'dispatch_to_integrations' => false,
                'message' => [...$payload, 'biz_opaque_callback_data' => IngestBridgeEvent::CALLBACK_PREFIX.$message->id],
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
        return ['provider' => WhatsAppSettings::BRIDGE, 'inbox_name' => $this->line->name, 'phone' => $this->line->phone, 'chatwoot_url' => null, 'can_manage' => true];
    }

    private static function refuseOptedOut(?string $phone): void
    {
        abort_if(ReplyTemplates::optedOut($phone), 422, 'Este cliente pidió no recibir mensajes de WhatsApp. Solo puedes responderle si vuelve a escribir.');
    }

    private function client(): BridgeClient
    {
        return BridgeClient::forSettings(BridgeSettings::of($this->tenant));
    }

    private function find(int $id): WhatsAppConversation
    {
        return $this->query()->with('assignee:id,name')->findOrFail($id);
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
            'assignee' => $conversation->assignee?->name,
            'assignee_id' => $conversation->assigned_to,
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

    private static function fileName(WhatsAppMessage $message): ?string
    {
        $name = $message->media['filename'] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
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
            'attachments' => $message->hasFile() ? [['type' => $message->type, 'url' => null, 'name' => self::fileName($message)]] : [],
        ];
    }
}
