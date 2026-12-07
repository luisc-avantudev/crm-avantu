<?php

namespace App\Domain\Sales\Http\Resources;

use App\Domain\Sales\Models\SalesPipeline;
use App\Domain\Sales\Models\SalesStage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SalesPipeline */
class PipelineResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'is_default' => $this->is_default,
            'stages' => $this->stages->map(fn (SalesStage $stage) => [
                'id' => $stage->id, 'name' => $stage->name, 'kind' => $stage->kind, 'probability' => $stage->probability, 'position' => $stage->position,
            ])->values(),
        ];
    }
}
