<?php

namespace App\Domain\Sales\Http\Requests;

use App\Domain\Sales\Models\SalesStage;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A pipeline with its full list of stages, in order. A stage without id is
 * new; a stage left out is deleted (only if it has no opportunities).
 * There must be at least one open stage, one won and one lost stage.
 */
class PipelineRequest extends FormRequest
{
    use ManagesSales;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'],
            'is_default' => ['sometimes', 'boolean'],
            'stages' => [$creating ? 'required' : 'sometimes', 'array', 'min:3', 'max:20', function (string $attribute, mixed $value, Closure $fail): void {
                $kinds = collect(is_array($value) ? $value : [])->countBy(fn ($stage) => is_array($stage) ? ($stage['kind'] ?? null) : null);
                if (($kinds[SalesStage::OPEN] ?? 0) < 1 || ($kinds[SalesStage::WON] ?? 0) !== 1 || ($kinds[SalesStage::LOST] ?? 0) !== 1) {
                    $fail('El pipeline necesita al menos una etapa abierta, una etapa «ganada» y una «perdida».');
                }
            }],
            'stages.*.id' => ['nullable', 'integer'],
            'stages.*.name' => ['required', 'string', 'max:120'],
            'stages.*.kind' => ['required', Rule::in(SalesStage::KINDS)],
            'stages.*.probability' => ['required', 'integer', 'min:0', 'max:100'],
        ];
    }
}
