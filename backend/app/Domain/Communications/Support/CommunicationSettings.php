<?php

namespace App\Domain\Communications\Support;

use App\Domain\Tenancy\Models\Tenant;

/**
 * The tenant's sending configuration, stored encrypted in tenants.settings.communications.
 * Test mode is on until an administrator turns it off on purpose.
 */
final readonly class CommunicationSettings
{
    public const CHANNELS = ['email', 'sms', 'whatsapp'];

    /** @param array{endpoint?: string|null, token?: string|null, from?: string|null, webhook_secret?: string|null} $gateway */
    public function __construct(
        public bool $enabled,
        public bool $testMode,
        public int $weeklyCap,
        public array $gateway,
    ) {}

    public static function of(Tenant $tenant): self
    {
        $settings = $tenant->settings['communications'] ?? [];
        $settings = is_array($settings) ? $settings : [];
        $gateway = is_array($settings['gateway'] ?? null) ? $settings['gateway'] : [];

        return new self(
            enabled: (bool) ($settings['enabled'] ?? false),
            testMode: (bool) ($settings['test_mode'] ?? true),
            weeklyCap: max(1, min(20, (int) ($settings['weekly_frequency_cap'] ?? 3))),
            gateway: $gateway,
        );
    }

    /** Messages really leave the CRM only when sending is on and test mode is off. */
    public function live(): bool
    {
        return $this->enabled && ! $this->testMode;
    }

    public function gatewayConfigured(): bool
    {
        return ! empty($this->gateway['endpoint']) && ! empty($this->gateway['token']);
    }

    public function webhookSecret(): ?string
    {
        $secret = $this->gateway['webhook_secret'] ?? null;

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    /** Status for a new message: simulated in test mode, paused when sending is off. */
    public function initialStatus(): string
    {
        return match (true) {
            $this->testMode => 'simulated',
            ! $this->enabled => 'scheduled',
            default => 'queued',
        };
    }

    /** @return array<string, mixed> what the API may show: never the token or the webhook secret */
    public function toPublicArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'test_mode' => $this->testMode,
            'weekly_frequency_cap' => $this->weeklyCap,
            'gateway_configured' => $this->gatewayConfigured(),
            'gateway_endpoint' => $this->gateway['endpoint'] ?? null,
            'from' => $this->gateway['from'] ?? null,
            'webhook_configured' => $this->webhookSecret() !== null,
        ];
    }

    /** @return array<string, mixed> */
    public function toStorage(): array
    {
        return [
            'enabled' => $this->enabled,
            'test_mode' => $this->testMode,
            'weekly_frequency_cap' => $this->weeklyCap,
            'gateway' => $this->gateway,
        ];
    }
}
