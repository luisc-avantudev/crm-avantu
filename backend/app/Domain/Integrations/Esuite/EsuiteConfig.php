<?php

namespace App\Domain\Integrations\Esuite;

use App\Domain\Integrations\Models\Integration;

/**
 * The eSuite settings of a tenant, read from its `integrations` row
 * (provider = esuite). Credentials live encrypted in `credentials`.
 */
final class EsuiteConfig
{
    public const SOURCE = 'esuite';

    /**
     * @param  list<string>  $finalConsumerIds  documents eSuite uses for anonymous sales ("consumidor final")
     */
    public function __construct(
        public readonly string $baseUrl,
        public readonly string $apiKey,
        public readonly string $username,
        public readonly string $password,
        public readonly int $timeout = 8,
        public readonly ?int $priceListId = null,
        public readonly ?int $warehouseId = null,
        public readonly int $invoiceStartId = 1,
        public readonly int $maxInvoicesPerRun = 2000,
        public readonly int $maxMissesInARow = 50,
        public readonly int $delayMs = 250,
        public readonly array $finalConsumerIds = ['222222222222'],
    ) {}

    public static function of(Integration $integration): ?self
    {
        $config = $integration->config ?? [];
        $credentials = $integration->credentials ?? [];
        $base = (string) ($config['base_url'] ?? '');
        $key = (string) ($credentials['api_key'] ?? '');
        $user = (string) ($credentials['username'] ?? '');
        $password = (string) ($credentials['password'] ?? '');
        if ($integration->provider !== 'esuite' || $base === '' || $key === '' || $user === '' || $password === '') {
            return null;
        }
        $int = fn (string $name): ?int => is_numeric($config[$name] ?? null) ? (int) $config[$name] : null;

        return new self(
            baseUrl: $base,
            apiKey: $key,
            username: $user,
            password: $password,
            timeout: max(2, min(60, $int('timeout') ?? 8)),
            priceListId: $int('price_list_id'),
            warehouseId: $int('warehouse_id'),
            invoiceStartId: max(1, $int('invoice_start_id') ?? 1),
            maxInvoicesPerRun: max(1, $int('max_invoices_per_run') ?? 2000),
            maxMissesInARow: max(1, $int('max_misses_in_a_row') ?? 50),
            delayMs: max(0, $int('delay_ms') ?? 250),
            finalConsumerIds: array_values(array_filter(array_map('strval', (array) ($config['final_consumer_ids'] ?? ['222222222222'])))),
        );
    }
}
