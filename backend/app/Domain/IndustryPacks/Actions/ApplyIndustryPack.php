<?php

namespace App\Domain\IndustryPacks\Actions;

use App\Domain\Accounts\Actions\ResolveCalculatedFields;
use App\Domain\Accounts\Commercial\InboxSettings;
use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\FieldDefinition;
use App\Domain\Accounts\Models\PriceList;
use App\Domain\Accounts\Support\FormulaGraph;
use App\Domain\Analytics\Support\AnalyticsSettings;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Models\CommunicationTemplate;
use App\Domain\Communications\Templates\TemplateVariables;
use App\Domain\IndustryPacks\IndustryPacks;
use App\Domain\Insights\Models\Segment;
use App\Domain\Insights\Segments\SegmentFields;
use App\Domain\Insights\Support\CycleSettings;
use App\Domain\Repurchase\Models\CrossSellRule;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Sales\Models\SalesPipeline;
use App\Domain\Sales\Models\SalesStage;
use App\Domain\Sales\Support\SalesSettings;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

/**
 * Applies an industry pack to a tenant: fields, objects, price lists,
 * pipelines, segments, templates, journeys, cross-sell rules and settings.
 *
 * It only adds: anything the tenant already has with the same key (or
 * pipeline name, or settings section) is left as it is, so applying a pack
 * twice changes nothing and never overwrites the tenant's own changes.
 * Journeys start paused: they send once the tenant sets up its channel.
 * The tenant's plan must include the modules the pack requires.
 */
final readonly class ApplyIndustryPack
{
    public function __construct(
        private IndustryPacks $packs,
        private TenantContext $context,
        private ResolveCalculatedFields $calculations,
    ) {}

    /**
     * @return array<string, int> what was created, per section
     */
    public function handle(Tenant $tenant, string $key): array
    {
        $pack = $this->packs->find($key);
        if ($pack === null) {
            throw ValidationException::withMessages(['industry_pack' => 'El paquete no existe.']);
        }
        $missing = array_values(array_filter($pack['requires_modules'], fn (string $module): bool => ! $tenant->hasModule($module)));
        if ($missing !== []) {
            throw ValidationException::withMessages(['industry_pack' => sprintf(
                'El paquete «%s» necesita el módulo %s, que el plan %s no incluye. Plan recomendado: %s.',
                $pack['name'], implode(' y ', array_map('strtoupper', $missing)), $tenant->plan, $pack['recommended_plan'],
            )]);
        }

        return $this->context->run($tenant, fn (Tenant $tenant): array => DB::transaction(function () use ($tenant, $pack): array {
            $created = [
                'account_fields' => $this->accountFields($pack['account_fields'] ?? []),
                'custom_objects' => $this->customObjects($pack['custom_objects'] ?? []),
                'price_lists' => $this->priceLists($pack['price_lists'] ?? [], $tenant),
                'pipelines' => $this->pipelines($pack['pipelines'] ?? []),
                'segments' => 0,
                'templates' => 0,
                'journeys' => 0,
                'cross_sell_rules' => $this->crossSellRules($pack['cross_sell_rules'] ?? []),
            ];
            [$created['segments'], $segmentIds] = $this->segments($pack['segments'] ?? []);
            [$created['templates'], $templateIds] = $this->templates($pack['templates'] ?? []);
            $created['journeys'] = $this->journeys($pack['journeys'] ?? [], $templateIds, $segmentIds);
            $created['settings'] = $this->settings($tenant, $pack['settings'] ?? []);

            $created['modules'] = $this->modules($tenant, $pack['enables_modules'] ?? []);
            $tenant->forceFill(['industry_pack' => $pack['key'], 'pack_applied_at' => Carbon::now()])->save();
            Feature::flushCache();

            activity('tenancy')
                ->performedOn($tenant)
                ->event('industry_pack_applied')
                ->withProperties(['pack' => $pack['key'], 'version' => $pack['version'], 'created' => $created])
                ->log("Paquete «{$pack['name']}» aplicado");

            return $created;
        }));
    }

    /**
     * Turns on the modules the pack brings (e.g. mascotas), as a tenant
     * override. A module the superadmin turned off on purpose stays off.
     *
     * @param  list<string>  $modules
     */
    private function modules(Tenant $tenant, array $modules): int
    {
        $features = is_array($tenant->features) ? $tenant->features : [];
        $created = 0;
        foreach ($modules as $module) {
            if (! array_key_exists($module, $features)) {
                $features[$module] = true;
                $created++;
            }
        }
        $tenant->features = $features === [] ? null : $features;

        return $created;
    }

    /** @param list<array<string, mixed>> $fields */
    private function accountFields(array $fields): int
    {
        $created = 0;
        $position = (int) FieldDefinition::query()->where('entity_type', 'account')->max('position');
        foreach ($fields as $field) {
            $model = FieldDefinition::query()->firstOrCreate(
                ['entity_type' => 'account', 'key' => $field['key']],
                [
                    'label' => $field['label'],
                    'type' => $field['type'],
                    'is_required' => (bool) ($field['is_required'] ?? false),
                    'options' => $field['options'] ?? [],
                    'position' => ++$position,
                ],
            );
            $created += (int) $model->wasRecentlyCreated;
        }

        return $created;
    }

    /** @param list<array<string, mixed>> $objects */
    private function customObjects(array $objects): int
    {
        $created = 0;
        foreach ($objects as $object) {
            // Same checks as the screen: formulas must point at fields of the object.
            FormulaGraph::validate($object['fields']);
            $model = CustomObjectType::query()->firstOrCreate(['key' => $object['key']], [
                'label' => $object['label'],
                'plural_label' => $object['plural_label'],
                'is_catalog' => (bool) ($object['is_catalog'] ?? false),
                'fields' => $object['fields'],
            ]);
            $created += (int) $model->wasRecentlyCreated;
            if (! $model->wasRecentlyCreated) {
                $this->upgradeObject($model, $object['fields']);
            }
        }

        return $created;
    }

    /**
     * Brings an object the pack created earlier up to the pack's current
     * version without undoing the tenant's own changes: adds the fields it
     * lacks and turns a field the pack now calculates (e.g. a pet's life
     * stage) into that calculation. Then recalculates its records.
     *
     * @param  list<array<string, mixed>>  $packFields
     */
    private function upgradeObject(CustomObjectType $model, array $packFields): void
    {
        $fields = $model->fields ?? [];
        $positions = array_flip(array_column($fields, 'key'));
        $changed = false;
        foreach ($packFields as $field) {
            $position = $positions[$field['key']] ?? null;
            if ($position === null) {
                $fields[] = $field;
                $changed = true;
            } elseif (($field['type'] ?? null) === 'calculated' && ($fields[$position]['type'] ?? null) !== 'calculated') {
                $fields[$position] = $field;
                $changed = true;
            }
        }
        if (! $changed) {
            return;
        }
        FormulaGraph::validate($fields);
        $model->update(['fields' => $fields]);
        $model->records()->orderBy('id')->each(function ($record) use ($fields): void {
            $record->update(['data' => $this->calculations->handle($fields, $record->data ?? [])]);
        });
    }

    /** @param list<array<string, mixed>> $lists */
    private function priceLists(array $lists, Tenant $tenant): int
    {
        $created = 0;
        foreach ($lists as $list) {
            $model = PriceList::query()->firstOrCreate(['key' => $list['key']], [
                'name' => $list['name'],
                'currency' => $tenant->currency,
                'is_active' => true,
            ]);
            $created += (int) $model->wasRecentlyCreated;
        }

        return $created;
    }

    /** @param list<array<string, mixed>> $pipelines */
    private function pipelines(array $pipelines): int
    {
        $created = 0;
        $hasDefault = SalesPipeline::query()->where('is_default', true)->exists();
        $position = (int) SalesPipeline::query()->max('position');
        foreach ($pipelines as $definition) {
            if (SalesPipeline::query()->where('name', $definition['name'])->exists()) {
                continue;
            }
            $isDefault = ! $hasDefault && (bool) ($definition['is_default'] ?? false);
            $pipeline = SalesPipeline::query()->create(['name' => $definition['name'], 'is_default' => $isDefault, 'position' => ++$position]);
            $hasDefault = $hasDefault || $isDefault;
            foreach ($definition['stages'] as $index => $stage) {
                SalesStage::query()->create([
                    'pipeline_id' => $pipeline->id,
                    'name' => $stage['name'],
                    'kind' => $stage['kind'],
                    'probability' => $stage['probability'],
                    'position' => $index,
                ]);
            }
            $created++;
        }

        return $created;
    }

    /**
     * @param  list<array<string, mixed>>  $segments
     * @return array{int, array<string, int>}
     */
    private function segments(array $segments): array
    {
        $created = 0;
        $ids = [];
        $fields = new SegmentFields;
        foreach ($segments as $segment) {
            foreach ($segment['rules']['conditions'] as $condition) {
                if (! $fields->exists($condition['field'])) {
                    throw ValidationException::withMessages(['industry_pack' => "El segmento «{$segment['name']}» usa un campo que no existe: {$condition['field']}."]);
                }
            }
            $model = Segment::query()->firstOrCreate(['key' => $segment['key']], [
                'name' => $segment['name'],
                'description' => $segment['description'] ?? null,
                'rules' => $segment['rules'],
                'is_active' => true,
            ]);
            $created += (int) $model->wasRecentlyCreated;
            $ids[$segment['key']] = $model->id;
        }

        return [$created, $ids];
    }

    /**
     * @param  list<array<string, mixed>>  $templates
     * @return array{int, array<string, int>}
     */
    private function templates(array $templates): array
    {
        $created = 0;
        $ids = [];
        $variables = app(TemplateVariables::class);
        foreach ($templates as $template) {
            $unknown = [...$variables->unknown((string) ($template['subject'] ?? '')), ...$variables->unknown($template['body'])];
            if ($unknown !== []) {
                throw ValidationException::withMessages(['industry_pack' => "La plantilla «{$template['name']}» usa variables que no existen: ".implode(', ', $unknown).'.']);
            }
            $model = CommunicationTemplate::query()->firstOrCreate(['key' => $template['key']], [
                'name' => $template['name'],
                'channel' => $template['channel'],
                'subject' => $template['subject'] ?? null,
                'body' => $template['body'],
                'is_active' => true,
            ]);
            $created += (int) $model->wasRecentlyCreated;
            $ids[$template['key']] = $model->id;
        }

        return [$created, $ids];
    }

    /**
     * @param  list<array<string, mixed>>  $journeys
     * @param  array<string, int>  $templateIds
     * @param  array<string, int>  $segmentIds
     */
    private function journeys(array $journeys, array $templateIds, array $segmentIds): int
    {
        $created = 0;
        foreach ($journeys as $journey) {
            $template = CommunicationTemplate::query()->findOrFail($templateIds[$journey['template']]);
            $settings = array_filter([
                'segment_id' => isset($journey['segment']) ? ($segmentIds[$journey['segment']] ?? null) : null,
                'holdout_percent' => $journey['holdout_percent'] ?? null,
                'conversion_window_days' => $journey['conversion_window_days'] ?? null,
            ], fn (mixed $value): bool => $value !== null);
            $model = CommunicationJourney::query()->firstOrCreate(['key' => $journey['key']], [
                'template_id' => $template->id,
                'name' => $journey['name'],
                'channel' => $template->channel,
                'anchor' => $journey['anchor'],
                'offset_days' => $journey['offset_days'],
                // Paused until the tenant sets up its channel (onboarding).
                'is_active' => false,
                'settings' => $settings === [] ? null : $settings,
            ]);
            $created += (int) $model->wasRecentlyCreated;
        }

        return $created;
    }

    /** @param list<array<string, mixed>> $rules */
    private function crossSellRules(array $rules): int
    {
        $created = 0;
        foreach ($rules as $rule) {
            $model = CrossSellRule::query()->firstOrCreate(['name' => $rule['name']], [
                'if_category' => $rule['if_category'],
                'suggest_category' => $rule['suggest_category'],
                'conditions' => $rule['conditions'] ?? [],
                'priority' => $rule['priority'] ?? 0,
                'is_active' => true,
            ]);
            $created += (int) $model->wasRecentlyCreated;
        }

        return $created;
    }

    /**
     * Settings sections the tenant has not configured yet, normalized like their screens do.
     *
     * @param  array<string, array<string, mixed>>  $sections
     */
    private function settings(Tenant $tenant, array $sections): int
    {
        $settings = $tenant->settings ?? [];
        $applied = 0;
        foreach ($sections as $section => $values) {
            if (array_key_exists($section, $settings)) {
                continue;
            }
            $settings[$section] = match ($section) {
                'sales' => SalesSettings::fromArray([...$values, 'lead_form_enabled' => false])->toArray(),
                'repurchase' => RepurchaseSettings::fromArray($values)->toArray(),
                'analytics' => AnalyticsSettings::fromArray($values)->toArray(),
                CycleSettings::SECTION => CycleSettings::fromArray($values)->toArray(),
                'commercial_inbox' => array_intersect_key($values, InboxSettings::DEFAULTS),
                default => $values,
            };
            $applied++;
        }
        if ($applied > 0) {
            $tenant->settings = $settings;
            $tenant->save();
        }

        return $applied;
    }
}
