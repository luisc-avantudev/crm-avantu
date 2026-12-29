<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;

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

    /**
     * @param  string|null  $assigned  `any` (someone answers it), `none` or `me` (only when the CRM manages the conversations)
     * @return array{items: list<array<string, mixed>>, total: int, has_more: bool, counts: array{all: int, assigned: int, none: int}} most recent first; `counts` has the status and search applied
     */
    abstract public function conversations(string $status, ?string $search, int $page, ?string $assigned = null, ?User $viewer = null): array;

    /** @return array<string, mixed> the conversation; fails with 404 when it is not the company's */
    abstract public function conversation(int $id): array;

    /** @return array{items: list<array<string, mixed>>, has_more: bool} oldest first */
    abstract public function messages(int $id, ?int $before): array;

    /** @return array<string, mixed> the reply as it was saved; delivery is confirmed later */
    abstract public function send(int $id, string $content, User $author): array;

    /**
     * Changes the status or who answers the conversation.
     *
     * @param  array{status?: string, assigned_to?: int|null}  $changes
     * @return array<string, mixed> the conversation
     */
    public function update(int $id, array $changes): array
    {
        $this->unavailable();
    }

    /**
     * Approved templates to write to this customer, with their variables filled.
     *
     * @param  array<string, mixed>  $conversation  with its `account`
     * @return array{items: list<array<string, mixed>>, hidden: int}
     */
    public function templates(array $conversation): array
    {
        $this->unavailable();
    }

    /**
     * Writes to the customer with an approved template, also after the 24 hours.
     *
     * @param  array<string, string>  $values  text of each variable
     * @return array<string, mixed> the message as it was saved
     */
    public function sendTemplate(int $id, string $templateId, array $values, User $author): array
    {
        $this->unavailable();
    }

    /**
     * Sends a file; it leaves once Bridge finishes loading it.
     *
     * @return array<string, mixed> the message as it was saved
     */
    public function sendFile(int $id, OutgoingFile $file, ?string $caption, User $author): array
    {
        $this->unavailable();
    }

    /**
     * The conversation with a number, to write first to a customer. Nothing is sent yet.
     *
     * @return array<string, mixed> the conversation
     */
    public function start(string $phone): array
    {
        $this->unavailable();
    }

    /**
     * What each agent did in a period and what they have open now.
     *
     * @param  CarbonImmutable  $until  exclusive
     * @return array{agents: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function performance(CarbonImmutable $from, CarbonImmutable $until): array
    {
        abort(422, 'Las conversaciones de la empresa están en Chatwoot. Consulta el desempeño de los agentes allá, en Informes.');
    }

    private function unavailable(): never
    {
        abort(422, 'Esto se hace en Chatwoot mientras las conversaciones de la empresa estén allá.');
    }

    /** @return array{provider: string, inbox_name: string, phone: string|null, chatwoot_url: string|null, can_manage: bool} `can_manage`: agents, status and templates are handled in the CRM */
    abstract public function describe(): array;
}
