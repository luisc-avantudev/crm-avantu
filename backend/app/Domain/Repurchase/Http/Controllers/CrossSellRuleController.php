<?php

namespace App\Domain\Repurchase\Http\Controllers;

use App\Domain\Repurchase\Http\Concerns\GuardsRepurchase;
use App\Domain\Repurchase\Http\Requests\CrossSellRuleRequest;
use App\Domain\Repurchase\Models\CrossSellRule;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Laravel\Pennant\Feature;

/** @tags Recompra */
class CrossSellRuleController extends Controller
{
    use GuardsRepurchase;

    public function index(): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => CrossSellRule::query()->with(['ifProduct:id,name', 'suggestProduct:id,name'])->orderByDesc('priority')->orderBy('id')->get()->map($this->present(...))]);
    }

    public function store(CrossSellRuleRequest $request): JsonResponse
    {
        abort_unless(Feature::active('b2c'), 404);
        $rule = CrossSellRule::query()->create($this->attributes($request->validated()));

        return response()->json(['data' => $this->present($rule->load(['ifProduct:id,name', 'suggestProduct:id,name']))], 201);
    }

    public function update(CrossSellRuleRequest $request, int $rule): JsonResponse
    {
        abort_unless(Feature::active('b2c'), 404);
        $record = CrossSellRule::query()->findOrFail($rule);
        $record->update($this->attributes($request->validated(), $record));

        return response()->json(['data' => $this->present($record->refresh()->load(['ifProduct:id,name', 'suggestProduct:id,name']))]);
    }

    public function destroy(int $rule): Response
    {
        $this->guard(manage: true);
        CrossSellRule::query()->findOrFail($rule)->delete();

        return response()->noContent();
    }

    /**
     * A rule triggers on a product or a category, and suggests a product or a category, never both.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, ?CrossSellRule $current = null): array
    {
        if (array_key_exists('if_product_id', $data) || array_key_exists('if_category', $data)) {
            $data['if_category'] = ($data['if_product_id'] ?? null) !== null ? null : ($data['if_category'] ?? $current?->if_category);
            $data['if_product_id'] ??= null;
        }
        if (array_key_exists('suggest_product_id', $data) || array_key_exists('suggest_category', $data)) {
            $data['suggest_category'] = ($data['suggest_product_id'] ?? null) !== null ? null : ($data['suggest_category'] ?? $current?->suggest_category);
            $data['suggest_product_id'] ??= null;
        }
        if (isset($data['conditions'])) {
            $data['conditions'] = array_filter($data['conditions'], fn ($value) => $value !== null);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function present(CrossSellRule $rule): array
    {
        return [
            'id' => $rule->id, 'name' => $rule->name,
            'if_product' => $rule->ifProduct === null ? null : ['id' => $rule->ifProduct->id, 'name' => $rule->ifProduct->name],
            'if_category' => $rule->if_category,
            'suggest_product' => $rule->suggestProduct === null ? null : ['id' => $rule->suggestProduct->id, 'name' => $rule->suggestProduct->name],
            'suggest_category' => $rule->suggest_category,
            'conditions' => (object) $rule->conditions, 'priority' => $rule->priority, 'is_active' => $rule->is_active,
        ];
    }
}
