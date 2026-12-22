<?php

namespace App\Domain\Communications\WhatsApp;

use App\Models\User;

/** Conversations read live from Chatwoot, only from the inbox chosen by the platform administrator. */
final class ChatwootConversations extends ConversationProvider
{
    private readonly ChatwootClient $client;

    public function __construct(private readonly WhatsAppSettings $settings)
    {
        $this->client = ChatwootClient::forSettings($settings);
    }

    public function conversations(string $status, ?string $search, int $page, ?string $assigned = null, ?User $viewer = null): array
    {
        return $this->client->conversations($this->settings->inboxId, $status, $search, $page, $assigned);
    }

    public function conversation(int $id): array
    {
        return $this->client->conversationIn($this->settings->inboxId, $id);
    }

    public function messages(int $id, ?int $before): array
    {
        return $this->client->messages($id, $before);
    }

    /** Chatwoot shows it as sent by the user who owns the token. */
    public function send(int $id, string $content, User $author): array
    {
        return $this->client->send($id, $content);
    }

    public function describe(): array
    {
        return [
            'provider' => WhatsAppSettings::CHATWOOT,
            'inbox_name' => $this->settings->inboxName,
            'phone' => $this->settings->phone,
            'chatwoot_url' => "{$this->settings->baseUrl}/app/accounts/{$this->settings->accountId}/inbox/{$this->settings->inboxId}",
            'can_manage' => false,
        ];
    }
}
