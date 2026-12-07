<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Sales\Models\SalesPipeline;
use App\Domain\Sales\Models\SalesStage;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The tenant's default pipeline, created with standard B2B stages the first
 * time the sales module is used. The tenant can rename, reorder and add stages.
 */
final class EnsureDefaultPipeline
{
    public const STAGES = [
        ['name' => 'Prospección', 'kind' => SalesStage::OPEN, 'probability' => 10],
        ['name' => 'Calificación', 'kind' => SalesStage::OPEN, 'probability' => 25],
        ['name' => 'Propuesta', 'kind' => SalesStage::OPEN, 'probability' => 50],
        ['name' => 'Negociación', 'kind' => SalesStage::OPEN, 'probability' => 75],
        ['name' => 'Ganada', 'kind' => SalesStage::WON, 'probability' => 100],
        ['name' => 'Perdida', 'kind' => SalesStage::LOST, 'probability' => 0],
    ];

    public function __construct(private readonly TenantContext $context) {}

    public function handle(): SalesPipeline
    {
        $existing = SalesPipeline::query()->where('is_default', true)->first();
        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function (): SalesPipeline {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['sales-pipeline:'.$this->context->id()]);
            $pipeline = SalesPipeline::query()->where('is_default', true)->first()
                ?? SalesPipeline::query()->orderBy('position')->orderBy('id')->first();
            if ($pipeline !== null) {
                $pipeline->update(['is_default' => true]);

                return $pipeline;
            }
            $pipeline = SalesPipeline::query()->create(['name' => 'Ventas', 'is_default' => true, 'position' => 0]);
            foreach (self::STAGES as $position => $stage) {
                SalesStage::query()->create([...$stage, 'pipeline_id' => $pipeline->id, 'position' => $position]);
            }

            return $pipeline;
        });
    }
}
