<?php

namespace App\Domain\Communications\Campaigns;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;

/**
 * How many recipients Bridge accepts per campaign. Bridge reports it with the
 * campaign list (`max_recipients`); it is remembered for a few minutes because the
 * audience screen asks on every filter change. Without an answer, Bridge's default
 * applies, so a slow or older Bridge never blocks the screen.
 */
final class RecipientLimit
{
    /** Bridge's default. */
    public const DEFAULT = 1000;

    private const MINUTES = 10;

    private const TIMEOUT = 5;

    public function __construct(private readonly TenantContext $context) {}

    public function get(): int
    {
        $key = BridgeSettings::of($this->context->getOrFail())->apiKey;
        if ($key === null) {
            return self::DEFAULT;
        }

        return (int) Cache::remember(
            'bridge-max-recipients:'.hash('sha256', config('services.bridge.base_url').'|'.$key),
            now()->addMinutes(self::MINUTES),
            fn (): int => $this->ask($key),
        );
    }

    private function ask(string $key): int
    {
        try {
            $limit = BridgeClient::forKey($key)->once(self::TIMEOUT)->get('/campaigns', ['per_page' => 1])['max_recipients'] ?? null;
        } catch (BridgeError) {
            return self::DEFAULT;
        }

        return is_int($limit) && $limit > 0 ? $limit : self::DEFAULT;
    }
}
