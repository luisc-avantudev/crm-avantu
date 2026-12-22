<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;

/**
 * Where the Conversaciones screen reads and writes, whatever service the company
 * uses. Conversations and messages have the same shape in all of them.
 */
abstract class ConversationProvider
{
    /** The company's provider, or null when none was chosen. */
    public static function of(Tenant $tenant): ?self
    {
        if (($line = BridgeLine::of($tenant)) !== null) {
            return new BridgeConversations($tenant, $line);
        }
        $settings = WhatsAppSettings::of($tenant);

        return $settings === null ? null : new ChatwootConversations($settings);
    }

    /** @return array{items: list<array<string, mixed>>, total: int, has_more: bool} most recent first */
    abstract public function conversations(string $status, ?string $search, int $page): array;

    /** @return array<string, mixed> the conversation; fails with 404 when it is not the company's */
    abstract public function conversation(int $id): array;

    /** @return array{items: list<array<string, mixed>>, has_more: bool} oldest first */
    abstract public function messages(int $id, ?int $before): array;

    /** @return array<string, mixed> the reply as it was saved; delivery is confirmed later */
    abstract public function send(int $id, string $content, User $author): array;

    /** @return array{provider: string, inbox_name: string, phone: string|null, chatwoot_url: string|null} */
    abstract public function describe(): array;
}
