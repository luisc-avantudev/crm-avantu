<?php

namespace App\Domain\Sales\Http\Controllers;

use App\Domain\Sales\Actions\EnsureDefaultPipeline;
use App\Domain\Sales\Http\Concerns\GuardsSales;
use App\Domain\Sales\Http\Requests\PipelineRequest;
use App\Domain\Sales\Http\Resources\PipelineResource;
use App\Domain\Sales\Models\Opportunity;
use App\Domain\Sales\Models\SalesPipeline;
use App\Domain\Sales\Models\SalesStage;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sales pipelines and their stages (phase 8).
 *
 * @tags Ventas B2B
 */
class PipelineController extends Controller
{
    use GuardsSales;

    public function index(EnsureDefaultPipeline $default): AnonymousResourceCollection
    {
        $this->guard();
        $default->handle();

        return PipelineResource::collection(SalesPipeline::query()->with('stages')->orderByDesc('is_default')->orderBy('position')->orderBy('id')->get());
    }

    public function store(PipelineRequest $request, EnsureDefaultPipeline $default): JsonResponse
    {
        $default->handle();
        $data = $request->validated();
        $pipeline = DB::transaction(function () use ($data): SalesPipeline {
            $pipeline = SalesPipeline::query()->create(['name' => $data['name'], 'position' => (int) SalesPipeline::query()->max('position') + 1]);
            $this->syncStages($pipeline, $data['stages']);
            if ($data['is_default'] ?? false) {
                $this->makeDefault($pipeline);
            }

            return $pipeline;
        });

        return (new PipelineResource($pipeline->load('stages')))->response()->setStatusCode(201);
    }

    public function update(PipelineRequest $request, int $pipeline): PipelineResource
    {
        $record = SalesPipeline::query()->findOrFail($pipeline);
        $data = $request->validated();
        DB::transaction(function () use ($record, $data): void {
            if (isset($data['name'])) {
                $record->update(['name' => $data['name']]);
            }
            if (isset($data['stages'])) {
                $this->syncStages($record, $data['stages']);
            }
            if ($data['is_default'] ?? false) {
                $this->makeDefault($record);
            }
        });

        return new PipelineResource($record->refresh()->load('stages'));
    }

    public function destroy(int $pipeline): Response
    {
        $this->guard(manage: true);
        $record = SalesPipeline::query()->findOrFail($pipeline);
        if ($record->is_default) {
            throw ValidationException::withMessages(['pipeline' => 'No se puede eliminar el pipeline predeterminado.']);
        }
        if (Opportunity::query()->where('pipeline_id', $record->id)->exists()) {
            throw ValidationException::withMessages(['pipeline' => 'El pipeline tiene oportunidades: muévelas antes de eliminarlo.']);
        }
        $record->delete();

        return response()->noContent();
    }

    /**
     * Updates the stages in the given order: existing ones by id, new ones
     * without id; stages left out are deleted if no opportunity uses them.
     *
     * @param  list<array{id?: int|null, name: string, kind: string, probability: int}>  $stages
     */
    private function syncStages(SalesPipeline $pipeline, array $stages): void
    {
        $current = $pipeline->stages()->get()->keyBy('id');
        $kept = [];
        // validated() can return the list out of order when some items lack a key (new stages have no id).
        ksort($stages);
        foreach (array_values($stages) as $position => $stage) {
            $id = $stage['id'] ?? null;
            $attributes = ['name' => $stage['name'], 'kind' => $stage['kind'], 'probability' => $stage['probability'], 'position' => $position];
            if ($id !== null) {
                $existing = $current->get($id) ?? throw ValidationException::withMessages(["stages.{$position}.id" => 'La etapa no pertenece a este pipeline.']);
                if ($existing->kind !== $stage['kind'] && Opportunity::query()->where('stage_id', $existing->id)->exists()) {
                    throw ValidationException::withMessages(["stages.{$position}.kind" => "La etapa «{$existing->name}» tiene oportunidades: no se puede cambiar su tipo."]);
                }
                $existing->update($attributes);
                $kept[] = $existing->id;
            } else {
                $kept[] = SalesStage::query()->create([...$attributes, 'pipeline_id' => $pipeline->id])->id;
            }
        }
        $removed = $current->keys()->diff($kept);
        if ($removed->isNotEmpty()) {
            $used = SalesStage::query()->whereIn('id', $removed)->whereHas('opportunities')->pluck('name');
            if ($used->isNotEmpty()) {
                throw ValidationException::withMessages(['stages' => 'Estas etapas tienen oportunidades y no se pueden eliminar: '.$used->implode(', ').'.']);
            }
            SalesStage::query()->whereIn('id', $removed)->delete();
        }
    }

    private function makeDefault(SalesPipeline $pipeline): void
    {
        SalesPipeline::query()->whereKeyNot($pipeline->id)->where('is_default', true)->update(['is_default' => false]);
        $pipeline->update(['is_default' => true]);
    }
}
