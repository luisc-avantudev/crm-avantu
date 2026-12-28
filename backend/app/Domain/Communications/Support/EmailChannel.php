<?php

namespace App\Domain\Communications\Support;

use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Tenancy\Models\Tenant;

/**
 * How the company prefers to send its email, stored in tenants.settings.email:
 * its own SMTP server or its Mailrelay account, both through Bridge, and the
 * default sender. Without a choice it is SMTP, as it always was.
 *
 * Senders live in Bridge under the company's key, so a new key drops the default
 * sender but keeps the preferred channel.
 */
final readonly class EmailChannel
{
    public const SMTP = 'smtp';

    public const MAILRELAY = 'mailrelay';

    public const PROVIDERS = [self::SMTP, self::MAILRELAY];

    public function __construct(
        public string $provider = self::SMTP,
        public ?string $profileId = null,
    ) {}

    public static function of(Tenant $tenant): self
    {
        $settings = $tenant->settings['email'] ?? [];
        $settings = is_array($settings) ? $settings : [];
        $provider = $settings['provider'] ?? null;
        $profile = $settings['profile_id'] ?? null;

        return new self(
            in_array($provider, self::PROVIDERS, true) ? $provider : self::SMTP,
            is_string($profile) && $profile !== '' ? $profile : null,
        );
    }

    /**
     * The channel journey emails leave by through Bridge, or null when the company has
     * no Bridge key or no default sender: then they go through the message gateway.
     */
    public static function forJourneys(Tenant $tenant): ?self
    {
        $channel = self::of($tenant);

        return $channel->profileId !== null && BridgeSettings::of($tenant)->configured() ? $channel : null;
    }

    /** Where Bridge keeps this provider's senders. */
    public function profilesPath(): string
    {
        return $this->provider === self::MAILRELAY ? '/email-profiles' : '/smtp-profiles';
    }

    /** @return array{provider: string, profile_id: string|null} */
    public function toArray(): array
    {
        return ['provider' => $this->provider, 'profile_id' => $this->profileId];
    }

    public static function save(Tenant $tenant, self $channel): void
    {
        $tenant->settings = [...($tenant->settings ?? []), 'email' => $channel->toArray()];
        $tenant->save();
    }

    /** The default sender belongs to the previous Bridge key: it is chosen again with the new one. */
    public static function forgetSender(Tenant $tenant): void
    {
        $channel = self::of($tenant);
        if ($channel->profileId !== null) {
            self::save($tenant, new self($channel->provider));
        }
    }
}
