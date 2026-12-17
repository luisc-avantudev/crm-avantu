<?php

namespace App\Domain\Communications\Audience;

use App\Domain\Accounts\Support\Pets;

/**
 * Who a campaign goes to: a channel, quick filters (one-click chips) and custom
 * filters. Everything is combined with AND; the values inside one filter with OR.
 */
final readonly class AudienceFilters
{
    /**
     * @param  list<string>  $quick  keys of QuickFilters::DEFINITIONS
     * @param  list<string>  $species
     * @param  list<string>  $lifeStages
     * @param  list<string>  $categories  product categories bought
     * @param  list<string>  $brands  product brands bought
     * @param  list<int>  $segmentIds  current member of any of them
     * @param  array{operator?: string, conditions?: list<array{field: string, operator: string, value?: string|null}>}  $rules  segment-style rules
     */
    public function __construct(
        public string $channel,
        public array $quick = [],
        public array $species = [],
        public array $lifeStages = [],
        public array $categories = [],
        public array $brands = [],
        public array $segmentIds = [],
        public ?int $repurchaseWithinDays = null,
        public ?string $lastPurchaseFrom = null,
        public ?string $lastPurchaseTo = null,
        public array $rules = [],
        public int $holdoutPercent = 0,
        public string $holdoutSeed = 'audience',
    ) {}

    /** @param array<string, mixed> $input validated by AudienceRequest */
    public static function fromArray(array $input): self
    {
        $strings = fn (string $key): array => array_values(array_unique(array_filter(
            array_map(fn (mixed $value): string => trim((string) $value), (array) ($input[$key] ?? [])),
            fn (string $value): bool => $value !== '',
        )));
        $rules = is_array($input['rules'] ?? null) ? $input['rules'] : [];
        // Species and life stage only count with the mascotas module.
        $pets = Pets::enabled();

        return new self(
            channel: (string) $input['channel'],
            quick: array_values(array_filter($strings('quick'), QuickFilters::available(...))),
            species: $pets ? $strings('species') : [],
            lifeStages: $pets ? $strings('life_stages') : [],
            categories: $strings('categories'),
            brands: $strings('brands'),
            segmentIds: array_values(array_unique(array_map('intval', (array) ($input['segment_ids'] ?? [])))),
            repurchaseWithinDays: isset($input['repurchase_within_days']) ? (int) $input['repurchase_within_days'] : null,
            lastPurchaseFrom: isset($input['last_purchase_from']) ? (string) $input['last_purchase_from'] : null,
            lastPurchaseTo: isset($input['last_purchase_to']) ? (string) $input['last_purchase_to'] : null,
            rules: [
                'operator' => (string) ($rules['operator'] ?? 'and'),
                'conditions' => array_values(array_map(fn (array $condition): array => [
                    'field' => (string) $condition['field'],
                    'operator' => (string) $condition['operator'],
                    'value' => isset($condition['value']) ? (string) $condition['value'] : null,
                ], array_filter((array) ($rules['conditions'] ?? []), 'is_array'))),
            ],
            holdoutPercent: (int) ($input['holdout_percent'] ?? 0),
            holdoutSeed: (string) ($input['holdout_seed'] ?? 'audience'),
        );
    }

    /** @return array<string, mixed> what was used, stored with the campaign */
    public function toArray(): array
    {
        return [
            'channel' => $this->channel,
            'quick' => $this->quick,
            'species' => $this->species,
            'life_stages' => $this->lifeStages,
            'categories' => $this->categories,
            'brands' => $this->brands,
            'segment_ids' => $this->segmentIds,
            'repurchase_within_days' => $this->repurchaseWithinDays,
            'last_purchase_from' => $this->lastPurchaseFrom,
            'last_purchase_to' => $this->lastPurchaseTo,
            'rules' => $this->rules,
            'holdout_percent' => $this->holdoutPercent,
        ];
    }
}
