<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Communications\Models\WhatsAppConversation;
use App\Domain\Communications\Models\WhatsAppMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Stores one of Bridge's normalized events: a message of the customer, a message
 * the company sent from its phone, or the delivery status of a reply. The same
 * event may arrive several times (webhook and periodic fetch) and is kept once.
 *
 * The payload is not in Bridge's OpenAPI; docs/integrations/bridge.md has the samples
 * its team gave.
 */
final class IngestBridgeEvent
{
    /** Marks the CRM's own replies in the data WhatsApp sends back with each status. */
    public const CALLBACK_PREFIX = 'rayo-crm-';

    public function __construct(private readonly BridgeLine $line) {}

    /**
     * @param  array<mixed>  $payload
     * @return bool whether something changed in the CRM
     */
    public function handle(array $payload): bool
    {
        $event = self::normalized($payload);
        $lineId = self::text($event['channel']['phoneNumberId'] ?? $event['phoneNumberId'] ?? $payload['phone_number_id'] ?? null);
        if ($lineId !== null && $lineId !== $this->line->id) {
            return false;
        }
        if (is_array($event['status'] ?? null)) {
            return $this->status($event, $event['status']);
        }

        return is_array($event['message'] ?? null) && $this->message($event, $event['message']);
    }

    /** @param array<mixed> $payload */
    public static function isComplete(array $payload): bool
    {
        $event = self::normalized($payload);

        return is_array($event['message'] ?? null) || is_array($event['status'] ?? null);
    }

    /** @param array<mixed> $payload */
    public static function isStatus(array $payload): bool
    {
        return is_array(self::normalized($payload)['status'] ?? null);
    }

    /**
     * When it happened, to store a batch in order.
     *
     * @param  array<mixed>  $payload
     */
    public static function time(array $payload): Carbon
    {
        $event = self::normalized($payload);

        return self::date($event['message']['timestamp'] ?? null) ?? self::date(is_array($event['status'] ?? null) ? ($event['status']['timestamp'] ?? null) : null)
            ?? self::date($payload['received_at'] ?? null) ?? now();
    }

    /**
     * @param  array<mixed>  $event
     * @param  array<mixed>  $message
     */
    private function message(array $event, array $message): bool
    {
        $id = self::text($message['id'] ?? null);
        if ($id === null || strlen($id) > 191) {
            return false;
        }
        // What Bridge itself sent (campaigns, reminders, the CRM's replies) is not a new conversation.
        if (strtolower((string) self::text($event['eventType'] ?? null)) === 'notification' || self::text($event['outbound']['id'] ?? null) !== null) {
            return $this->link(self::text($event['outbound']['id'] ?? null), $id);
        }

        $from = self::contact($message['from'] ?? null);
        $outgoing = in_array(strtolower((string) self::text($event['direction'] ?? null)), ['outbound', 'out'], true)
            || ($from !== null && $from === self::contact($this->line->phone));
        $contact = $outgoing
            ? self::contact($message['to'] ?? null) ?? self::contact($event['contact']['waId'] ?? null)
            : self::contact($event['contact']['waId'] ?? null) ?? $from;
        if ($contact === null) {
            return false;
        }
        $type = mb_substr(strtolower(self::text($message['type'] ?? null) ?? 'text'), 0, 30);
        $time = min(self::date($message['timestamp'] ?? null) ?? now(), now());

        return DB::transaction(function () use ($event, $message, $id, $outgoing, $contact, $type, $time): bool {
            $conversation = $this->conversation($contact);
            $stored = WhatsAppMessage::query()->createOrFirst(['provider_message_id' => $id], [
                'conversation_id' => $conversation->id,
                'direction' => $outgoing ? 'outgoing' : 'incoming',
                'type' => $type,
                'body' => self::body($message, $type),
                'media' => in_array($type, WhatsAppMessage::FILE_TYPES, true) ? self::media($message, $type) : null,
                'status' => $outgoing ? 'sent' : null,
                'occurred_at' => $time,
            ]);
            if (! $stored->wasRecentlyCreated) {
                return false;
            }
            $conversation->showLast($stored);
            if (! $outgoing) {
                $name = self::text($event['contact']['name'] ?? null);
                $conversation->contact_name = $name === null ? $conversation->contact_name : mb_substr($name, 0, 191);
                $conversation->last_inbound_at = $conversation->last_inbound_at === null ? $time : max($conversation->last_inbound_at, $time);
                $conversation->unread_count++;
                $conversation->status = 'open';
            }
            $conversation->save();

            return true;
        });
    }

    /** The locked conversation, so two events at once cannot lose an unread message. */
    private function conversation(string $contact): WhatsAppConversation
    {
        $conversation = WhatsAppConversation::query()->createOrFirst(['phone_number_id' => $this->line->id, 'contact_id' => $contact]);

        return WhatsAppConversation::query()->lockForUpdate()->findOrFail($conversation->id);
    }

    /**
     * @param  array<mixed>  $event
     * @param  array<mixed>  $status
     */
    private function status(array $event, array $status): bool
    {
        $value = strtolower((string) self::text($status['status'] ?? null));
        if (! in_array($value, ['sent', 'delivered', 'read', 'failed'], true)) {
            return false;
        }
        $id = self::text($status['messageId'] ?? $status['id'] ?? null);
        $bridgeId = self::text($event['outbound']['id'] ?? null);
        $callback = (string) self::text($status['businessOpaqueCallbackData'] ?? $status['biz_opaque_callback_data'] ?? null);
        $own = str_starts_with($callback, self::CALLBACK_PREFIX) ? substr($callback, strlen(self::CALLBACK_PREFIX)) : '';

        return DB::transaction(function () use ($id, $bridgeId, $own, $value, $status): bool {
            $outgoing = fn () => WhatsAppMessage::query()->where('direction', 'outgoing')->lockForUpdate();
            $message = ($id === null ? null : $outgoing()->where('provider_message_id', $id)->first())
                ?? ($bridgeId === null ? null : $outgoing()->where('bridge_message_id', $bridgeId)->first())
                ?? (ctype_digit($own) && strlen($own) < 19 ? $outgoing()->find((int) $own) : null);
            if ($message === null) {
                return false;
            }
            $message->provider_message_id ??= $id;
            $message->advanceTo($value, self::failure($status['errors'] ?? null));
            $changed = $message->isDirty();
            $message->save();

            return $changed;
        });
    }

    /** Bridge says which WhatsApp id a reply of the CRM got. */
    private function link(?string $bridgeId, string $id): bool
    {
        return $bridgeId !== null && WhatsAppMessage::query()->where('bridge_message_id', $bridgeId)->whereNull('provider_message_id')->update(['provider_message_id' => $id]) > 0;
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    private static function normalized(array $payload): array
    {
        foreach (['normalized', 'normalized_json'] as $key) {
            $inner = $payload[$key] ?? null;
            $inner = is_string($inner) ? json_decode($inner, true) : $inner;
            if (is_array($inner)) {
                return $inner;
            }
        }

        return $payload;
    }

    /** @param array<mixed> $message */
    private static function body(array $message, string $type): ?string
    {
        $part = is_array($message[$type] ?? null) ? $message[$type] : [];
        $content = is_array($message['content'] ?? null) ? $message['content'] : [];
        $interactive = is_array($message['interactive'] ?? null) ? $message['interactive'] : [];
        foreach ([
            $message['text'] ?? null, $part['body'] ?? null, $content['body'] ?? null, $part['caption'] ?? null, $content['caption'] ?? null,
            $part['text'] ?? null, $interactive['button_reply']['title'] ?? null, $interactive['list_reply']['title'] ?? null,
            $part['emoji'] ?? null, $content['emoji'] ?? null,
        ] as $candidate) {
            if (($text = self::text($candidate)) !== null) {
                return mb_substr($text, 0, 10_000);
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $message
     * @return array<string, scalar>|null
     */
    private static function media(array $message, string $type): ?array
    {
        $source = is_array($message[$type] ?? null) ? $message[$type] : (is_array($message['content'] ?? null) ? $message['content'] : []);
        $media = [];
        foreach (array_slice($source, 0, 20, true) as $key => $value) {
            if (is_string($key) && is_scalar($value) && strlen((string) $value) <= 500) {
                $media[$key] = $value;
            }
        }

        return $media === [] ? null : $media;
    }

    private static function failure(mixed $errors): ?string
    {
        $first = is_array($errors) ? (array_is_list($errors) ? ($errors[0] ?? null) : $errors) : null;

        return is_array($first) ? self::text($first['title'] ?? $first['message'] ?? null) : null;
    }

    /** Digits for a phone number; WhatsApp's own id as it comes when the number is hidden. */
    private static function contact(mixed $value): ?string
    {
        $text = self::text($value);
        if ($text === null || strlen($text) > 100) {
            return null;
        }
        if (preg_match('/^\+?[\d\s().-]+$/', $text) !== 1) {
            return $text;
        }
        $digits = preg_replace('/\D/', '', $text) ?? '';

        return strlen($digits) >= 8 ? $digits : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }

    private static function date(mixed $value): ?Carbon
    {
        try {
            return match (true) {
                is_numeric($value) && (float) $value > 0 => Carbon::createFromTimestamp((int) ((float) $value > 100_000_000_000 ? (float) $value / 1000 : $value)),
                is_string($value) && $value !== '' => Carbon::parse($value),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }
}
