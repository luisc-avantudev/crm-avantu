<?php

namespace App\Domain\IndustryPacks;

use App\Domain\Accounts\Commercial\InboxSettings;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Insights\Segments\SegmentFields;
use App\Domain\Sales\Models\SalesStage;
use App\Domain\Tenancy\Plans;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Industry packs: initial configuration applied when a tenant is created
 * (README, section 11). They are data, not code: one JSON file per pack in
 * backend/packs/, checked against the format below (docs/industry-packs.md).
 */
final class IndustryPacks
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $packs = null;

    public function __construct(private readonly Plans $plans, private readonly ?string $path = null) {}

    /** @return array<string, array<string, mixed>> packs by key, in file name order */
    public function all(): array
    {
        if ($this->packs !== null) {
            return $this->packs;
        }

        $packs = [];
        $files = glob(($this->path ?? base_path('packs')).'/*.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $pack = $this->validate(basename($file), json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR));
            $packs[$pack['key']] = $pack;
        }

        return $this->packs = $packs;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->all());
    }

    /** @return array<string, mixed>|null */
    public function find(string $key): ?array
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * What each pack brings, for the panels (without its full definition).
     *
     * @return list<array<string, mixed>>
     */
    public function summaries(): array
    {
        return array_values(array_map(fn (array $pack): array => [
            'key' => $pack['key'],
            'name' => $pack['name'],
            'description' => $pack['description'],
            'requires_modules' => $pack['requires_modules'],
            'optional_modules' => $pack['optional_modules'] ?? [],
            'enables_modules' => $pack['enables_modules'] ?? [],
            'recommended_plan' => $pack['recommended_plan'],
            'highlights' => $pack['highlights'] ?? [],
            'counts' => [
                'account_fields' => count($pack['account_fields'] ?? []),
                'custom_objects' => count($pack['custom_objects'] ?? []),
                'pipelines' => count($pack['pipelines'] ?? []),
                'price_lists' => count($pack['price_lists'] ?? []),
                'segments' => count($pack['segments'] ?? []),
                'templates' => count($pack['templates'] ?? []),
                'journeys' => count($pack['journeys'] ?? []),
                'cross_sell_rules' => count($pack['cross_sell_rules'] ?? []),
            ],
        ], $this->all()));
    }

    /**
     * The pack format. A pack that does not match it is never applied.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $modules = $this->plans->modules();
        $fieldTypes = ['text', 'number', 'date', 'boolean', 'email', 'select'];

        return [
            'key' => ['required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9-]*$/'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['required', 'string', 'max:500'],
            'version' => ['required', 'integer', 'min:1'],
            'requires_modules' => ['present', 'array'],
            'requires_modules.*' => [Rule::in($modules)],
            'optional_modules' => ['sometimes', 'array'],
            'optional_modules.*' => [Rule::in($modules)],
            // Modules the pack turns on for the tenant (outside its plan), e.g. mascotas.
            'enables_modules' => ['sometimes', 'array'],
            'enables_modules.*' => [Rule::in($modules)],
            'recommended_plan' => ['required', Rule::in($this->plans->names())],
            'highlights' => ['sometimes', 'array', 'max:8'],
            'highlights.*' => ['string', 'max:160'],

            'account_fields' => ['sometimes', 'array', 'max:40'],
            'account_fields.*.key' => ['required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_]*$/', 'distinct'],
            'account_fields.*.label' => ['required', 'string', 'max:120'],
            'account_fields.*.type' => ['required', Rule::in($fieldTypes)],
            'account_fields.*.is_required' => ['sometimes', 'boolean'],
            'account_fields.*.options' => ['required_if:account_fields.*.type,select', 'array', 'max:100'],
            'account_fields.*.options.*' => ['string', 'max:120'],

            'custom_objects' => ['sometimes', 'array', 'max:10'],
            'custom_objects.*.key' => ['required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_-]*$/', 'distinct'],
            'custom_objects.*.label' => ['required', 'string', 'max:120'],
            'custom_objects.*.plural_label' => ['required', 'string', 'max:120'],
            'custom_objects.*.is_catalog' => ['sometimes', 'boolean'],
            'custom_objects.*.fields' => ['required', 'array', 'min:1', 'max:60'],
            'custom_objects.*.fields.*.key' => ['required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_]*$/'],
            'custom_objects.*.fields.*.label' => ['required', 'string', 'max:120'],
            'custom_objects.*.fields.*.type' => ['required', Rule::in([...$fieldTypes, 'calculated'])],
            'custom_objects.*.fields.*.required' => ['sometimes', 'boolean'],
            'custom_objects.*.fields.*.options' => ['sometimes', 'array', 'max:100'],
            'custom_objects.*.fields.*.formula' => ['required_if:custom_objects.*.fields.*.type,calculated', 'array'],

            'price_lists' => ['sometimes', 'array', 'max:10'],
            'price_lists.*.key' => ['required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_-]*$/', 'distinct'],
            'price_lists.*.name' => ['required', 'string', 'max:120'],

            'pipelines' => ['sometimes', 'array', 'max:5'],
            'pipelines.*.name' => ['required', 'string', 'max:120', 'distinct'],
            'pipelines.*.is_default' => ['sometimes', 'boolean'],
            'pipelines.*.stages' => ['required', 'array', 'min:3', 'max:20'],
            'pipelines.*.stages.*.name' => ['required', 'string', 'max:120'],
            'pipelines.*.stages.*.kind' => ['required', Rule::in(SalesStage::KINDS)],
            'pipelines.*.stages.*.probability' => ['required', 'integer', 'min:0', 'max:100'],

            'segments' => ['sometimes', 'array', 'max:20'],
            'segments.*.key' => ['required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/', 'distinct'],
            'segments.*.name' => ['required', 'string', 'max:160'],
            'segments.*.description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'segments.*.rules' => ['required', 'array:operator,conditions'],
            'segments.*.rules.operator' => ['required', 'in:and,or'],
            'segments.*.rules.conditions' => ['required', 'array', 'min:1', 'max:30'],
            'segments.*.rules.conditions.*.field' => ['required', 'string', 'max:120'],
            'segments.*.rules.conditions.*.operator' => ['required', Rule::in(SegmentFields::OPERATORS)],
            'segments.*.rules.conditions.*.value' => ['nullable', 'string', 'max:255'],

            'templates' => ['sometimes', 'array', 'max:30'],
            'templates.*.key' => ['required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/', 'distinct'],
            'templates.*.name' => ['required', 'string', 'max:160'],
            'templates.*.channel' => ['required', Rule::in(CommunicationSettings::CHANNELS)],
            'templates.*.subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'templates.*.body' => ['required', 'string', 'max:20000'],

            'journeys' => ['sometimes', 'array', 'max:30'],
            'journeys.*.key' => ['required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_-]*$/', 'distinct'],
            'journeys.*.name' => ['required', 'string', 'max:160'],
            'journeys.*.template' => ['required', 'string'],
            'journeys.*.anchor' => ['required', Rule::in(CommunicationJourney::ANCHORS)],
            'journeys.*.offset_days' => ['required', 'integer', 'min:-60', 'max:60'],
            'journeys.*.segment' => ['sometimes', 'nullable', 'string'],
            'journeys.*.holdout_percent' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'journeys.*.conversion_window_days' => ['sometimes', 'integer', 'min:1', 'max:90'],

            'cross_sell_rules' => ['sometimes', 'array', 'max:30'],
            'cross_sell_rules.*.name' => ['required', 'string', 'max:160', 'distinct'],
            'cross_sell_rules.*.if_category' => ['required', 'string', 'max:160'],
            'cross_sell_rules.*.suggest_category' => ['required', 'string', 'max:160'],
            'cross_sell_rules.*.conditions' => ['sometimes', 'array:within_days,min_days_since'],
            'cross_sell_rules.*.priority' => ['sometimes', 'integer', 'min:-100', 'max:100'],

            'settings' => ['sometimes', 'array:sales,repurchase,purchase_cycles,analytics,scoring_rules,commercial_inbox'],
            'settings.commercial_inbox' => ['sometimes', 'array:'.implode(',', [...InboxSettings::QUEUES, 'default_channel'])],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validate(string $file, mixed $pack): array
    {
        if (! is_array($pack)) {
            throw new RuntimeException("Industry pack {$file} is not a JSON object.");
        }

        $validator = Validator::make($pack, $this->rules());
        $validator->after(function ($validator) use ($pack): void {
            $templates = array_column($pack['templates'] ?? [], 'key');
            $segments = array_column($pack['segments'] ?? [], 'key');
            foreach ($pack['journeys'] ?? [] as $i => $journey) {
                if (! in_array($journey['template'] ?? null, $templates, true)) {
                    $validator->errors()->add("journeys.{$i}.template", 'The journey template must be one of the pack templates.');
                }
                if (($journey['segment'] ?? null) !== null && ! in_array($journey['segment'], $segments, true)) {
                    $validator->errors()->add("journeys.{$i}.segment", 'The journey segment must be one of the pack segments.');
                }
            }
            foreach ($pack['pipelines'] ?? [] as $i => $pipeline) {
                $kinds = array_count_values(array_column($pipeline['stages'] ?? [], 'kind'));
                if (($kinds[SalesStage::OPEN] ?? 0) < 1 || ($kinds[SalesStage::WON] ?? 0) !== 1 || ($kinds[SalesStage::LOST] ?? 0) !== 1) {
                    $validator->errors()->add("pipelines.{$i}.stages", 'A pipeline needs at least one open stage, one won and one lost stage.');
                }
            }
            $defaults = count(array_filter($pack['pipelines'] ?? [], fn (array $pipeline): bool => (bool) ($pipeline['is_default'] ?? false)));
            if ($defaults > 1) {
                $validator->errors()->add('pipelines', 'Only one pipeline can be the default one.');
            }
        });

        if ($validator->fails()) {
            throw new RuntimeException("Industry pack {$file} is invalid: ".json_encode($validator->errors()->toArray(), JSON_UNESCAPED_UNICODE));
        }

        return $pack;
    }
}
