<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Integrations\Support\SafeUrl;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Client for one company's Chatwoot account (Application API v1), cloud or
 * self-hosted. Every answer is reduced to the fields the CRM uses: Chatwoot
 * returns channel credentials to administrator tokens, and those must not
 * reach the browser. See docs/integrations/chatwoot.md.
 *
 * Nothing is retried, so a timeout cannot send a message twice.
 */
final class ChatwootClient
{
    /** Chatwoot returns the latest 20 messages, or the 20 before a given one. */
    private const MESSAGES_PER_PAGE = 20;

    /** Chatwoot's default page size (CONVERSATION_RESULTS_PER_PAGE). */
    private const CONVERSATIONS_PER_PAGE = 25;

    private const DIRECTIONS = [0 => 'incoming', 1 => 'outgoing', 2 => 'activity', 3 => 'outgoing'];

    private readonly string $baseUrl;

    public function __construct(
        string $baseUrl,
        private readonly int $accountId,
        private readonly string $token,
        private readonly int $timeout = 15,
    ) {
        $this->baseUrl = WhatsAppSettings::normalizeUrl($baseUrl);
    }

    public static function forSettings(WhatsAppSettings $settings): self
    {
        return new self($settings->baseUrl, $settings->accountId, $settings->token);
    }

    /**
     * The account's inboxes, WhatsApp ones first. Inboxes of type API are
     * included because WhatsApp bridges connect through them.
     *
     * @return list<array{id: int, name: string, phone: string|null, is_whatsapp: bool}>
     */
    public function inboxes(): array
    {
        $inboxes = [];
        foreach (self::rows($this->request('GET', '/inboxes')['payload'] ?? null) as $row) {
            $type = (string) ($row['channel_type'] ?? '');
            $whatsapp = $type === 'Channel::Whatsapp' || ($type === 'Channel::TwilioSms' && ($row['medium'] ?? null) === 'whatsapp');
            if ($whatsapp || $type === 'Channel::Api') {
                $inboxes[] = [
                    'id' => (int) ($row['id'] ?? 0),
                    'name' => (string) ($row['name'] ?? ''),
                    'phone' => self::text($row['phone_number'] ?? null),
                    'is_whatsapp' => $whatsapp,
                ];
            }
        }
        usort($inboxes, fn (array $a, array $b): int => [$b['is_whatsapp'], $a['name']] <=> [$a['is_whatsapp'], $b['name']]);

        return $inboxes;
    }

    /**
     * The accounts the token's user belongs to, to tell which part of the access
     * is wrong: this call does not depend on the account number.
     *
     * @return list<array{id: int, name: string}>
     */
    public function accounts(): array
    {
        return array_map(
            fn (array $row): array => ['id' => (int) ($row['id'] ?? 0), 'name' => (string) ($row['name'] ?? '')],
            self::rows($this->call('GET', '/api/v1/profile')['accounts'] ?? null),
        );
    }

    /**
     * One page of an inbox's conversations, most recent first.
     *
     * @param  string|null  $assigned  `any` or `none`
     * @return array{items: list<array<string, mixed>>, total: int, has_more: bool, counts: array{all: int, assigned: int, none: int}}
     */
    public function conversations(int $inboxId, string $status, ?string $search, int $page, ?string $assigned = null): array
    {
        $type = match ($assigned) {
            'any' => 'assigned',
            'none' => 'unassigned',
            default => 'all',
        };
        $query = ['inbox_id' => $inboxId, 'assignee_type' => $type, 'status' => $status, 'page' => $page];
        if ($search !== null && $search !== '') {
            $query['q'] = $search;
        }
        $data = $this->request('GET', '/conversations', ['query' => $query])['data'] ?? [];
        $rows = self::rows(is_array($data) ? ($data['payload'] ?? null) : null);
        // Chatwoot counts every group on each request, whichever one was asked for.
        $meta = is_array($data) && is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $all = (int) ($meta['all_count'] ?? 0);
        $none = (int) ($meta['unassigned_count'] ?? 0);
        $counts = ['all' => $all, 'assigned' => (int) ($meta['assigned_count'] ?? max(0, $all - $none)), 'none' => $none];
        $total = match ($assigned) {
            'any' => $counts['assigned'],
            'none' => $counts['none'],
            default => $counts['all'],
        };

        return [
            'items' => array_map(self::conversation(...), $rows),
            'total' => $total,
            'has_more' => $rows !== [] && $total > $page * self::CONVERSATIONS_PER_PAGE,
            'counts' => $counts,
        ];
    }

    /** @return array<string, mixed> the conversation, only when it belongs to that inbox */
    public function conversationIn(int $inboxId, int $conversationId): array
    {
        $row = $this->request('GET', "/conversations/{$conversationId}");
        if ((int) ($row['inbox_id'] ?? 0) !== $inboxId) {
            throw new ChatwootError('La conversación no existe en Chatwoot.', 404);
        }

        return self::conversation($row);
    }

    /** @return array{items: list<array<string, mixed>>, has_more: bool} oldest first */
    public function messages(int $conversationId, ?int $before = null): array
    {
        $rows = self::rows($this->request('GET', "/conversations/{$conversationId}/messages", $before === null ? [] : ['query' => ['before' => $before]])['payload'] ?? null);

        return ['items' => array_map(self::message(...), $rows), 'has_more' => count($rows) >= self::MESSAGES_PER_PAGE];
    }

    /** @return array<string, mixed> the message as Chatwoot saved it; delivery is confirmed later */
    public function send(int $conversationId, string $content): array
    {
        return self::message($this->request('POST', "/conversations/{$conversationId}/messages", [
            'json' => ['content' => $content, 'message_type' => 'outgoing', 'private' => false],
        ]));
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<mixed>
     */
    private function request(string $method, string $path, array $options = []): array
    {
        return $this->call($method, "/api/v1/accounts/{$this->accountId}{$path}", $options);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<mixed>
     */
    private function call(string $method, string $path, array $options = []): array
    {
        // Checked on every call: the host's DNS may change after it was saved.
        if (($problem = SafeUrl::problem($this->baseUrl)) !== null) {
            throw new ChatwootError($problem, 422);
        }
        try {
            // `Authorization: Bearer` only exists since Chatwoot 4.19. Chatwoot documents this header with
            // underscores, but Nginx drops those by default; with hyphens Rails reads the same header.
            $response = Http::withHeaders(['api-access-token' => $this->token])->acceptJson()
                ->withoutRedirecting()->connectTimeout(5)->timeout($this->timeout)
                ->send($method, $this->baseUrl.$path, $options);
        } catch (Throwable $error) {
            throw new ChatwootError('Chatwoot no respondió. Revisa la dirección o intenta de nuevo en unos minutos.', 502, $error);
        }
        if (! $response->successful()) {
            throw self::failure($response);
        }
        $json = $response->json();
        if (! is_array($json)) {
            throw new ChatwootError('Esa dirección no respondió como Chatwoot. Revisa la URL.', 422);
        }

        return $json;
    }

    private static function failure(Response $response): ChatwootError
    {
        [$status, $message] = match (true) {
            $response->status() === 401 => [422, 'Chatwoot rechazó el acceso. Revisa el token y el número de cuenta.'],
            $response->status() === 403 => [422, 'El usuario del token no tiene permiso para esto en Chatwoot.'],
            $response->status() === 404 => [404, 'Chatwoot no encontró lo solicitado.'],
            $response->status() === 422 => [422, 'Chatwoot rechazó los datos.'],
            $response->status() === 429 => [503, 'Chatwoot está recibiendo demasiadas solicitudes. Intenta en un momento.'],
            $response->redirect() => [422, 'Esa dirección redirige a otra. Escribe la URL final de Chatwoot.'],
            default => [502, "Chatwoot respondió con un error ({$response->status()})."],
        };

        return new ChatwootError($message, $status, upstreamStatus: $response->status());
    }

    /**
     * @param  array<mixed>  $row
     * @return array<string, mixed>
     */
    private static function conversation(array $row): array
    {
        $meta = is_array($row['meta'] ?? null) ? $row['meta'] : [];
        $sender = is_array($meta['sender'] ?? null) ? $meta['sender'] : [];
        $last = $row['last_non_activity_message'] ?? null;

        return [
            'id' => (int) ($row['id'] ?? 0),
            'status' => (string) ($row['status'] ?? 'open'),
            'contact_name' => self::text($sender['name'] ?? null),
            'contact_phone' => self::text($sender['phone_number'] ?? null),
            'assignee' => self::text($meta['assignee']['name'] ?? null),
            // Chatwoot's agents are not CRM users.
            'assignee_id' => null,
            'unread_count' => (int) ($row['unread_count'] ?? 0),
            // Outside WhatsApp's 24-hour window Chatwoot answers false: only an approved template may be sent.
            'can_reply' => (bool) ($row['can_reply'] ?? true),
            'last_activity_at' => self::time($row['last_activity_at'] ?? $row['timestamp'] ?? null),
            'last_message' => is_array($last) ? [
                'content' => mb_substr((string) ($last['content'] ?? ''), 0, 160),
                'direction' => self::DIRECTIONS[(int) ($last['message_type'] ?? 0)] ?? 'incoming',
                'has_attachments' => ! empty($last['attachments']),
            ] : null,
        ];
    }

    /**
     * @param  array<mixed>  $row
     * @return array<string, mixed>
     */
    private static function message(array $row): array
    {
        $sender = is_array($row['sender'] ?? null) ? $row['sender'] : [];
        $attributes = is_array($row['content_attributes'] ?? null) ? $row['content_attributes'] : [];

        return [
            'id' => (int) ($row['id'] ?? 0),
            'content' => self::text($row['content'] ?? null),
            'direction' => self::DIRECTIONS[(int) ($row['message_type'] ?? 0)] ?? 'incoming',
            /** Internal note between agents: the customer does not see it. */
            'private' => (bool) ($row['private'] ?? false),
            'status' => self::text($row['status'] ?? null),
            'error' => self::text($attributes['external_error'] ?? null),
            'sender' => self::text($sender['name'] ?? null),
            'created_at' => self::time($row['created_at'] ?? null),
            'attachments' => array_values(array_filter(array_map(function (array $file): ?array {
                $url = self::text($file['data_url'] ?? null);

                return $url !== null && preg_match('#^https?://#i', $url) === 1
                    ? ['type' => (string) ($file['file_type'] ?? 'file'), 'url' => $url, 'name' => null]
                    : null;
            }, self::rows($row['attachments'] ?? null)))),
        ];
    }

    /** @return list<array<mixed>> */
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }

    private static function time(mixed $value): ?string
    {
        return is_numeric($value) && (int) $value > 0 ? now()->setTimestamp((int) $value)->toIso8601String() : null;
    }
}
