<?php

namespace App\Domain\Integrations\Actions;

use App\Domain\Accounts\Models\Product;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\Models\IntegrationRun;
use App\Domain\Integrations\Models\InventoryLevel;
use Illuminate\Support\Facades\DB;

/**
 * Stores the stock a source system pushes (generic fallback connector, README
 * section 10). Idempotent: each product and store keeps one row, so a page can
 * be sent again safely. Products are found by the source's external id, or by SKU.
 */
final class SyncInventory
{
    /**
     * @param  list<array{external_id?: string|null, sku?: string|null, store?: string|null, quantity: int|float|string, reserved?: int|float|string|null}>  $items
     * @return array{updated: int, unmatched: int, errors: list<array{index: int, message: string}>}
     */
    public function handle(string $source, array $items): array
    {
        $run = IntegrationRun::query()->create(['operation' => 'inventory_sync', 'source' => $source, 'started_at' => now()]);
        $result = ['updated' => 0, 'unmatched' => 0, 'errors' => []];

        DB::transaction(function () use ($source, $items, &$result): void {
            foreach ($items as $index => $item) {
                $product = $this->product($source, $item);
                if ($product === null) {
                    $result['unmatched']++;
                    $result['errors'][] = ['index' => $index, 'message' => 'Producto no encontrado: '.($item['external_id'] ?? $item['sku'] ?? '')];

                    continue;
                }
                InventoryLevel::query()->updateOrCreate(
                    ['product_id' => $product->id, 'store' => trim((string) ($item['store'] ?? ''))],
                    ['quantity' => (float) $item['quantity'], 'reserved' => (float) ($item['reserved'] ?? 0), 'source' => $source, 'synced_at' => now()],
                );
                $result['updated']++;
            }
        });

        $run->update(['finished_at' => now(), 'read' => count($items), 'updated' => $result['updated'], 'failed' => $result['unmatched'], 'errors' => array_slice($result['errors'], 0, 100)]);
        Integration::query()->update(['last_synced_at' => now()]);

        return $result;
    }

    /** @param array{external_id?: string|null, sku?: string|null} $item */
    private function product(string $source, array $item): ?Product
    {
        if (! empty($item['external_id'])) {
            $product = Product::query()->where('source', $source)->where('external_id', $item['external_id'])->first();
            if ($product !== null) {
                return $product;
            }
        }

        return empty($item['sku']) ? null : Product::query()->where('sku', $item['sku'])->first();
    }
}
