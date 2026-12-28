<?php

namespace App\Domain\Communications\Bridge;

use App\Domain\Tenancy\Models\Tenant;

/**
 * The tenant's Bridge connection, stored in tenants.settings.bridge (the whole
 * settings column is encrypted). The API key identifies the client in Bridge:
 * every request made with it only sees and creates that client's campaigns,
 * templates and SMTP profiles. The key is never sent back to the browser.
 */
final readonly class BridgeSettings
{
    /**
     * The webhook fields belong to the campaign-events subscription registered
     * in Bridge for this key; a new key starts without one.
     */
    public function __construct(
        public ?string $apiKey,
        public ?string $connectedAt,
        public ?string $webhookSecret = null,
        public ?string $webhookSubscriptionId = null,
        /** The subscription also brings the email events (opens, bounces, opt-outs). */
        public bool $webhookEmails = false,
    ) {}

    public static function of(Tenant $tenant): self
    {
        $settings = $tenant->settings['bridge'] ?? [];
        $settings = is_array($settings) ? $settings : [];
        $key = $settings['api_key'] ?? null;

        return new self(
            apiKey: is_string($key) && $key !== '' ? $key : null,
            connectedAt: is_string($settings['connected_at'] ?? null) ? $settings['connected_at'] : null,
            webhookSecret: is_string($settings['webhook_secret'] ?? null) && $settings['webhook_secret'] !== '' ? $settings['webhook_secret'] : null,
            webhookSubscriptionId: is_string($settings['webhook_subscription_id'] ?? null) ? $settings['webhook_subscription_id'] : null,
            webhookEmails: ($settings['webhook_emails'] ?? null) === true,
        );
    }

    public function configured(): bool
    {
        return $this->apiKey !== null;
    }

    /** The last characters of the key, so people can tell which key is saved. */
    public function keyHint(): ?string
    {
        return $this->apiKey === null ? null : '…'.mb_substr($this->apiKey, -4);
    }

    /** @return array<string, mixed> what the API may show: never the key itself */
    public function toPublicArray(): array
    {
        return [
            'configured' => $this->configured(),
            'key_hint' => $this->keyHint(),
            'connected_at' => $this->connectedAt,
            'base_url' => (string) config('services.bridge.base_url'),
            'webhook_configured' => $this->webhookSecret !== null,
            'webhook_emails' => $this->webhookSecret !== null && $this->webhookEmails,
        ];
    }

    /** @return array<string, mixed>|null */
    public function toStorage(): ?array
    {
        return $this->apiKey === null ? null : array_filter([
            'api_key' => $this->apiKey,
            'connected_at' => $this->connectedAt,
            'webhook_secret' => $this->webhookSecret,
            'webhook_subscription_id' => $this->webhookSubscriptionId,
            'webhook_emails' => $this->webhookEmails ?: null,
        ], fn (string|bool|null $value): bool => $value !== null);
    }

    public static function save(Tenant $tenant, ?self $settings): void
    {
        $stored = $tenant->settings ?? [];
        unset($stored['bridge']);
        if ($settings?->toStorage() !== null) {
            $stored['bridge'] = $settings->toStorage();
        }
        $tenant->settings = $stored;
        $tenant->save();
    }
}
