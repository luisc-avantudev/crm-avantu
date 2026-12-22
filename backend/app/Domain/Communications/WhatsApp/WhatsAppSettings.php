<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Tenancy\Models\Tenant;

/**
 * Which service handles a company's WhatsApp conversations, stored in
 * tenants.settings.whatsapp (the whole settings column is encrypted). Only the
 * platform administrator chooses it. The access token is never sent back.
 *
 * An instance is a Chatwoot connection. When the provider is Bridge, the line is
 * in BridgeLine and the key is the one campaigns already use (BridgeSettings).
 */
final readonly class WhatsAppSettings
{
    public const CHATWOOT = 'chatwoot';

    public const BRIDGE = 'bridge';

    /** Avantu's own inbox over Meta's Cloud API: offered as "coming soon", not selectable yet. */
    public const OWN = 'own';

    public function __construct(
        public string $baseUrl,
        public int $accountId,
        public string $token,
        public int $inboxId,
        public string $inboxName,
        public ?string $phone,
        public string $connectedAt,
    ) {}

    /** The company's Chatwoot connection, or null when it uses another provider or none. */
    public static function of(Tenant $tenant): ?self
    {
        $settings = $tenant->settings['whatsapp'] ?? null;
        $chatwoot = is_array($settings) && ($settings['provider'] ?? null) === self::CHATWOOT ? ($settings['chatwoot'] ?? null) : null;
        if (! is_array($chatwoot)) {
            return null;
        }

        return new self(
            baseUrl: (string) $chatwoot['base_url'],
            accountId: (int) $chatwoot['account_id'],
            token: (string) $chatwoot['token'],
            inboxId: (int) $chatwoot['inbox_id'],
            inboxName: (string) $chatwoot['inbox_name'],
            phone: isset($chatwoot['phone']) ? (string) $chatwoot['phone'] : null,
            connectedAt: (string) $chatwoot['connected_at'],
        );
    }

    /** @return string|null `chatwoot`, `bridge`, or null when the company has no provider */
    public static function providerOf(Tenant $tenant): ?string
    {
        return match (true) {
            self::of($tenant) !== null => self::CHATWOOT,
            BridgeLine::of($tenant) !== null => self::BRIDGE,
            default => null,
        };
    }

    public static function save(Tenant $tenant, ?self $settings): void
    {
        $stored = $tenant->settings ?? [];
        unset($stored['whatsapp']);
        if ($settings !== null) {
            $stored['whatsapp'] = ['provider' => self::CHATWOOT, 'chatwoot' => [
                'base_url' => $settings->baseUrl,
                'account_id' => $settings->accountId,
                'token' => $settings->token,
                'inbox_id' => $settings->inboxId,
                'inbox_name' => $settings->inboxName,
                'phone' => $settings->phone,
                'connected_at' => $settings->connectedAt,
            ]];
        }
        $tenant->settings = $stored;
        $tenant->save();
    }

    /** @return array<string, mixed> what the superadmin sees: never the token or the secret */
    public static function toAdminArray(Tenant $tenant): array
    {
        $settings = self::of($tenant);

        return [
            'provider' => self::providerOf($tenant),
            'chatwoot' => $settings === null ? null : [
                'base_url' => $settings->baseUrl,
                'account_id' => $settings->accountId,
                'token_hint' => '…'.mb_substr($settings->token, -4),
                'inbox_id' => $settings->inboxId,
                'inbox_name' => $settings->inboxName,
                'phone' => $settings->phone,
                'connected_at' => $settings->connectedAt,
            ],
            'bridge' => BridgeLine::of($tenant)?->toAdminArray(),
        ];
    }

    public static function normalizeUrl(string $url): string
    {
        return rtrim(trim($url), '/');
    }
}
