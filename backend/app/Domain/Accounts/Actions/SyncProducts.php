<?php

namespace App\Domain\Accounts\Actions;

use App\Domain\Accounts\Models\Product;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Idempotent product upsert on (tenant, source, external_id). */
final class SyncProducts
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{records: Collection<int, Product>, created: int, updated: int}
     */
    public function handle(string $source, array $rows): array
    {
        $created = 0;
        $updated = 0;
        $records = DB::transaction(function () use ($source, $rows, &$created, &$updated) {
            foreach ($rows as $row) {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$this->context->id().':product:'.$source.':'.$row['external_id']]);
                $product = Product::query()->where('source', $source)->where('external_id', $row['external_id'])->first();
                if ($product === null) {
                    Product::query()->create(['source' => $source, ...$row]);
                    $created++;
                } else {
                    $product->update($row);
                    $updated++;
                }
            }

            return Product::query()->where('source', $source)->whereIn('external_id', array_column($rows, 'external_id'))->get();
        });

        return ['records' => $records, 'created' => $created, 'updated' => $updated];
    }
}
