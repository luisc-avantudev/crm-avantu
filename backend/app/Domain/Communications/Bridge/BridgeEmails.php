<?php

namespace App\Domain\Communications\Bridge;

use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Communications\Support\EmailChannel;
use Illuminate\Support\Str;

/**
 * Journey emails sent one by one through Bridge (POST /transactional-emails) with
 * the company's channel and default sender: SMTP or Mailrelay.
 *
 * Bridge recognizes a repeated Idempotency-Key with the same body and answers with
 * the email it already registered. So each request is saved in the message
 * (metadata.email_request) before it leaves, and stays there until Bridge answers:
 * a retry after a lost answer repeats it exactly and the customer never gets two.
 * The body is kept as text because Postgres reorders the keys of a JSON object.
 */
final class BridgeEmails
{
    public const REQUEST = 'email_request';

    /** What Bridge accepts as plain text. */
    public const MAX_TEXT = 30000;

    public function __construct(private readonly BridgeClient $client) {}

    /**
     * Returns the message changes once Bridge registered the email.
     *
     * @return array<string, mixed>
     */
    public function send(CommunicationMessage $message, EmailChannel $channel, string $to, string $subject, string $text): array
    {
        $request = $message->metadata[self::REQUEST] ?? null;
        if (! is_array($request)) {
            $mailrelay = $channel->provider === EmailChannel::MAILRELAY;
            $request = ['key' => 'crm-'.Str::uuid(), 'provider' => $channel->provider, 'body' => json_encode([
                $mailrelay ? 'profile_id' : 'smtp_profile_id' => $channel->profileId,
                'to' => $to, 'subject' => $subject, 'text' => $text,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
            $message->update(['metadata' => [...$message->metadata, self::REQUEST => $request]]);
        }

        /** @var array{to: string, subject: string, text: string} $body */
        $body = json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR);

        try {
            $json = $this->client->post('/transactional-emails', $body, ['Idempotency-Key' => $request['key']]);
        } catch (BridgeError $error) {
            // Refused: nothing was registered, so the next attempt starts over with fresh data.
            if (in_array($error->httpStatus, [404, 422], true)) {
                $message->update(['metadata' => array_diff_key($message->metadata, [self::REQUEST => true])]);
            }
            throw $error;
        }
        $item = is_array($json['item'] ?? null) ? $json['item'] : $json;
        $id = $item['id'] ?? null;

        return [
            'status' => 'sent',
            'sent_at' => now(),
            'provider_message_id' => is_string($id) && $id !== '' ? $id : null,
            'error' => null,
            'metadata' => [
                ...array_diff_key($message->metadata, [self::REQUEST => true, 'delivery' => true]),
                'provider' => 'bridge',
                'email_provider' => $request['provider'],
                'rendered' => ['subject' => $body['subject'], 'body' => $body['text']],
            ],
        ];
    }

    /**
     * What changes in the message with the status Bridge reports: queued, sending,
     * accepted (the server or Mailrelay took it), delivered, failed or uncertain.
     * The last one stays as sent, because sending it again could duplicate it.
     *
     * @param  array<mixed>  $item
     * @return array<string, mixed>
     */
    public static function changes(CommunicationMessage $message, array $item): array
    {
        $status = is_string($item['status'] ?? null) ? strtolower($item['status']) : '';
        if ($status === '' || $status === ($message->metadata['delivery'] ?? null)) {
            return [];
        }
        // Webhook events may arrive out of order: what already ended does not go back.
        if (in_array($message->status, ['delivered', 'failed', 'replied'], true) && ! in_array($status, ['delivered', 'failed'], true)) {
            return [];
        }
        $error = is_string($item['error'] ?? null) && $item['error'] !== '' ? mb_substr($item['error'], 0, 2000) : null;

        return [
            'status' => match ($status) {
                'delivered' => 'delivered',
                'failed' => 'failed',
                default => $message->status,
            },
            'error' => match ($status) {
                'failed' => $error ?? 'Bridge no pudo enviar el correo.',
                'uncertain' => 'Bridge no pudo confirmar si el correo salió. Revísalo con el cliente antes de escribirle otra vez.',
                default => null,
            },
            'metadata' => [...$message->metadata, 'delivery' => $status],
        ];
    }
}
