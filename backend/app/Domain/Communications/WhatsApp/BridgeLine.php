<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Tenancy\Models\Tenant;

/**
 * The WhatsApp line a company answers through Bridge, stored in
 * tenants.settings.whatsapp. It uses the company's Bridge API key
 * (BridgeSettings), so campaigns and conversations share one connection.
 */
final readonly class BridgeLine
{
    /**
     * Without a subscription Bridge cannot notify the CRM (it runs on a private
     * address): messages are then only fetched every minute.
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $phone,
        public string $connectedAt,
        public ?string $subscriptionId = null,
        public ?string $webhookSecret = null,
    ) {}

    public static function of(Tenant $tenant): ?self
    {
        $settings = $tenant->settings['whatsapp'] ?? null;
        $line = is_array($settings) && ($settings['provider'] ?? null) === WhatsAppSettings::BRIDGE ? ($settings['bridge'] ?? null) : null;
        if (! is_array($line)) {
            return null;
        }

        return new self(
            id: (string) $line['phone_number_id'],
            name: (string) $line['name'],
            phone: isset($line['phone']) ? (string) $line['phone'] : null,
            connectedAt: (string) $line['connected_at'],
            subscriptionId: isset($line['subscription_id']) ? (string) $line['subscription_id'] : null,
            webhookSecret: isset($line['webhook_secret']) ? (string) $line['webhook_secret'] : null,
        );
    }

    public static function save(Tenant $tenant, self $line): void
    {
        $tenant->settings = [...($tenant->settings ?? []), 'whatsapp' => ['provider' => WhatsAppSettings::BRIDGE, 'bridge' => [
            'phone_number_id' => $line->id,
            'name' => $line->name,
            'phone' => $line->phone,
            'connected_at' => $line->connectedAt,
            'subscription_id' => $line->subscriptionId,
            'webhook_secret' => $line->webhookSecret,
        ]]];
        $tenant->save();
    }

    /** @return array{phone_number_id: string, name: string, phone: string|null, connected_at: string, instant: bool} never the secret */
    public function toAdminArray(): array
    {
        return [
            'phone_number_id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'connected_at' => $this->connectedAt,
            /** Bridge notifies each message; otherwise the CRM asks every minute. */
            'instant' => $this->webhookSecret !== null,
        ];
    }
}
