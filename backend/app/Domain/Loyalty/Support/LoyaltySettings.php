<?php

namespace App\Domain\Loyalty\Support;

use App\Domain\Tenancy\Models\Tenant;

/**
 * The company's points rule (tenants.settings.loyalty): one point for every
 * amount_per_point spent, whole points only, and the fewest points that can be
 * redeemed at once. The webhook takes events only once it has a token.
 */
final readonly class LoyaltySettings
{
    public const MODULE = 'loyalty';

    public function __construct(
        public float $amountPerPoint = 5000,
        public int $minRedeemPoints = 30,
        public ?string $webhookToken = null,
    ) {}

    public static function of(Tenant $tenant): self
    {
        $stored = $tenant->settings['loyalty'] ?? [];

        return self::fromArray(is_array($stored) ? $stored : []);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            amountPerPoint: max(1, (float) ($data['amount_per_point'] ?? 5000)),
            minRedeemPoints: max(1, (int) ($data['min_redeem_points'] ?? 30)),
            webhookToken: is_string($data['webhook_token'] ?? null) && $data['webhook_token'] !== '' ? $data['webhook_token'] : null,
        );
    }

    public function pointsFor(float $amount): int
    {
        return $amount <= 0 ? 0 : (int) floor(round($amount / $this->amountPerPoint, 6));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['amount_per_point' => $this->amountPerPoint, 'min_redeem_points' => $this->minRedeemPoints, 'webhook_token' => $this->webhookToken];
    }

    /** @param array<string, mixed> $changes */
    public function with(array $changes): self
    {
        return self::fromArray([...$this->toArray(), ...$changes]);
    }

    public function save(Tenant $tenant): void
    {
        $tenant->settings = [...($tenant->settings ?? []), 'loyalty' => $this->toArray()];
        $tenant->save();
    }
}
