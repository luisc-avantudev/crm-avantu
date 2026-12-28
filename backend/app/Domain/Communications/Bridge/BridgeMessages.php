<?php

namespace App\Domain\Communications\Bridge;

use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Communications\Models\CommunicationTemplate;
use App\Domain\Communications\Support\EmailChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * WhatsApp journey reminders sent one by one through Bridge (POST /messages); the
 * emails go in BridgeEmails. Outside the 24-hour window Meta requires an
 * approved template, so a WhatsApp journey template is linked to one: its
 * variables are filled from the CRM variables chosen for each of them.
 */
final class BridgeMessages
{
    /** Messages are followed this long after sending, for late delivery receipts. */
    public const RECENT_DAYS = 3;

    public function __construct(private readonly BridgeClient $client) {}

    /**
     * @param  array<string, string>  $values  every Bridge variable of the template with its text
     * @return string|null Bridge's message id
     */
    public function send(CommunicationTemplate $template, string $phone, array $values): ?string
    {
        $bridge = $template->bridge ?? throw new BridgeError('La plantilla no está vinculada a una plantilla de Bridge.', 422);
        $json = $this->client->post('/messages', [
            'phone_number_id' => $bridge['phone_number_id'],
            'to' => ltrim($phone, '+'),
            'dispatch_to_integrations' => false,
            'message' => [
                'type' => 'template',
                'template' => [
                    'name' => $bridge['template_name'],
                    'language' => ['code' => $bridge['language']],
                    'components' => self::components($bridge, $values),
                ],
            ],
        ]);
        $item = (array) ($json['item'] ?? $json['data'] ?? $json);
        $id = $item['id'] ?? $item['message_id'] ?? null;

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    /**
     * Meta components with named parameters for the header text and the body.
     *
     * @param  array<string, mixed>  $bridge
     * @param  array<string, string>  $values
     * @return list<array<string, mixed>>
     */
    public static function components(array $bridge, array $values): array
    {
        $components = [];
        foreach (['header' => (string) ($bridge['header_text'] ?? ''), 'body' => (string) ($bridge['body'] ?? '')] as $type => $text) {
            $names = WhatsAppTemplate::variables($text);
            if ($names !== []) {
                $components[] = ['type' => $type, 'parameters' => array_map(
                    fn (string $name) => ['type' => 'text', 'parameter_name' => $name, 'text' => $values[$name] ?? ''],
                    $names,
                )];
            }
        }

        return $components;
    }

    /**
     * The CRM body for a linked template: Bridge's text with each of its variables
     * replaced by the CRM variable that fills it, so previews and the message
     * history show what the customer gets.
     *
     * @param  array<string, string>  $variables  Bridge variable => CRM variable key
     */
    public static function crmBody(string $text, array $variables): string
    {
        return preg_replace_callback(
            WhatsAppTemplate::VARIABLE,
            fn (array $match) => isset($variables[$match[1]]) ? '{{ '.$variables[$match[1]].' }}' : $match[0],
            $text,
        ) ?? $text;
    }

    /**
     * Refreshes the delivery status of journey messages sent through Bridge, WhatsApp and email.
     *
     * @return array{checked: int, changed: int}
     */
    public function syncStatuses(): array
    {
        $result = ['checked' => 0, 'changed' => 0];
        // Delivered WhatsApp messages are followed too, until they are read. Emails, until Bridge has nothing else to say.
        $messages = CommunicationMessage::query()->whereNotNull('provider_message_id')
            ->where(fn ($query) => $query->where('status', 'sent')
                ->orWhere(fn ($query) => $query->where('status', 'delivered')->where('channel', 'whatsapp')->whereNull('metadata->read_at')))
            // An SMTP server never says more than "accepted".
            ->where(fn ($query) => $query->where('channel', 'whatsapp')->orWhere('metadata->email_provider', '!=', EmailChannel::SMTP)
                ->orWhereNull('metadata->delivery')->orWhere('metadata->delivery', '!=', 'accepted'))
            ->where('metadata->provider', 'bridge')->where('sent_at', '>=', now()->subDays(self::RECENT_DAYS))
            ->orderBy('id')->limit(500)->get();

        foreach ($messages as $message) {
            try {
                $json = $this->client->get(($message->channel === 'email' ? '/transactional-emails/' : '/messages/').rawurlencode((string) $message->provider_message_id));
            } catch (BridgeError $error) {
                Log::warning('Bridge message status failed', ['message_id' => $message->id, 'error' => $error->getMessage()]);

                continue;
            }
            $result['checked']++;
            $item = (array) ($json['item'] ?? $json['data'] ?? $json);
            if ($message->channel === 'email') {
                $changes = BridgeEmails::changes($message, $item);
                if ($changes !== []) {
                    $message->update($changes);
                    $result['changed']++;
                }

                continue;
            }
            $status = self::status($item['status'] ?? null);
            $read = self::isRead($item['status'] ?? null);
            if ($status !== null && ($status !== $message->status || ($read && ! isset($message->metadata['read_at'])))) {
                $error = $item['error'] ?? $item['last_error'] ?? null;
                $message->update([
                    'status' => $status,
                    'error' => $status === 'failed' ? mb_substr((string) (is_array($error) ? ($error['message'] ?? 'Bridge no pudo entregar el mensaje.') : ($error ?? 'Bridge no pudo entregar el mensaje.')), 0, 2000) : null,
                    'metadata' => $read ? [...$message->metadata, 'read_at' => self::readAt($item)] : $message->metadata,
                ]);
                $result['changed']++;
            }
        }

        return $result;
    }

    /** Whether WhatsApp reported the message as read (only when the person has read receipts on). */
    public static function isRead(mixed $status): bool
    {
        return strtolower(is_scalar($status) ? (string) $status : '') === 'read';
    }

    /**
     * When the message was read: Bridge's last update time, or now.
     *
     * @param  array<mixed>  $item
     */
    private static function readAt(array $item): string
    {
        foreach (['read_at', 'status_at', 'updated_at'] as $key) {
            if (is_string($item[$key] ?? null) && $item[$key] !== '') {
                try {
                    return Carbon::parse($item[$key])->toIso8601String();
                } catch (\Throwable) {
                }
            }
        }

        return now()->toIso8601String();
    }

    /**
     * The CRM status for a Bridge/Meta message status. Read counts as delivered
     * (the read time goes to metadata.read_at);
     * statuses still on the way (queued, accepted, sent) keep the message as sent.
     */
    public static function status(mixed $status): ?string
    {
        $status = strtolower(is_scalar($status) ? (string) $status : '');

        return match (true) {
            in_array($status, ['delivered', 'read'], true) => 'delivered',
            in_array($status, ['failed', 'undelivered', 'rejected', 'error', 'expired'], true) => 'failed',
            default => null,
        };
    }
}
