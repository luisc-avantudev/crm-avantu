<?php

namespace App\Domain\Communications\Http\Requests;

use App\Domain\Communications\Audience\AudienceFilters;
use App\Domain\Communications\Audience\QuickFilters;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Identity\Permissions;
use App\Domain\Insights\Segments\SegmentFields;
use App\Domain\Insights\Segments\SegmentRules;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Filters of a campaign audience (preview and CSV). */
class AudienceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::ACCOUNTS_VIEW) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'channel' => ['required', Rule::in(CommunicationSettings::CHANNELS)],
            ...self::filterRules(),
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * Rules for the audience filters, under `$prefix` when they are nested (campaigns).
     *
     * @return array<string, mixed>
     */
    public static function filterRules(string $prefix = ''): array
    {
        $tenantId = app(TenantContext::class)->id();
        $rules = [
            'quick' => ['sometimes', 'array', 'max:'.count(QuickFilters::DEFINITIONS)],
            'quick.*' => ['string', Rule::in(array_keys(QuickFilters::DEFINITIONS))],
            'species' => ['sometimes', 'array', 'max:20'],
            'species.*' => ['string', 'max:80'],
            'life_stages' => ['sometimes', 'array', 'max:20'],
            'life_stages.*' => ['string', 'max:80'],
            'categories' => ['sometimes', 'array', 'max:50'],
            'categories.*' => ['string', 'max:160'],
            'brands' => ['sometimes', 'array', 'max:50'],
            'brands.*' => ['string', 'max:160'],
            'segment_ids' => ['sometimes', 'array', 'max:20'],
            'segment_ids.*' => ['integer', Rule::exists('segments', 'id')->where('tenant_id', $tenantId)],
            'repurchase_within_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:180'],
            'last_purchase_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'last_purchase_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$prefix.'last_purchase_from'],
            'rules' => ['sometimes', 'array:operator,conditions'],
            'rules.operator' => ['required_with:'.$prefix.'rules', 'in:and,or'],
            'rules.conditions' => ['sometimes', 'array', 'max:'.SegmentRules::MAX_CONDITIONS],
            'rules.conditions.*.field' => ['required', 'string', 'max:120'],
            'rules.conditions.*.operator' => ['required', Rule::in(SegmentFields::OPERATORS)],
            'rules.conditions.*.value' => ['nullable', 'string', 'max:255'],
            'holdout_percent' => ['sometimes', 'integer', 'min:0', 'max:50'],
        ];
        $prefixed = [];
        foreach ($rules as $key => $rule) {
            $prefixed[$prefix.$key] = $rule;
        }

        return $prefixed;
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [fn (Validator $validator) => self::checkConditions($validator, (array) $this->input('rules.conditions', []))];
    }

    /** @param array<mixed> $conditions */
    public static function checkConditions(Validator $validator, array $conditions, string $prefix = ''): void
    {
        $fields = new SegmentFields;
        foreach ($conditions as $i => $condition) {
            if (! is_array($condition) || ! is_string($condition['field'] ?? null)) {
                continue;
            }
            $expression = $fields->expression($condition['field']);
            if ($expression === null) {
                $validator->errors()->add("{$prefix}rules.conditions.{$i}.field", 'El campo no existe o no está activo.');

                continue;
            }
            $operator = (string) ($condition['operator'] ?? '');
            $needsValue = ! in_array($operator, ['is_set', 'is_not_set', 'contains'], true);
            if ($needsValue && $expression['numeric'] && ! is_numeric($condition['value'] ?? null)) {
                $validator->errors()->add("{$prefix}rules.conditions.{$i}.value", 'Este campo solo admite números.');
            }
        }
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'channel' => 'canal', 'quick' => 'filtros rápidos', 'species' => 'especies', 'life_stages' => 'etapas de vida',
            'categories' => 'categorías', 'brands' => 'marcas', 'segment_ids' => 'segmentos',
            'repurchase_within_days' => 'días para la recompra', 'last_purchase_from' => 'última compra desde',
            'last_purchase_to' => 'última compra hasta', 'holdout_percent' => 'grupo de control',
        ];
    }

    public function filters(): AudienceFilters
    {
        return AudienceFilters::fromArray($this->validated());
    }
}
