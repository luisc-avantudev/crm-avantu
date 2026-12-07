<?php

namespace App\Domain\Tenancy;

use Illuminate\Contracts\Config\Repository;

/**
 * Subscription plans (config/plans.php): which modules and limits each one has.
 */
final readonly class Plans
{
    public function __construct(private Repository $config) {}

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->all());
    }

    /**
     * @return list<string>
     */
    public function modules(): array
    {
        /** @var list<string> */
        return $this->config->get('plans.modules', []);
    }

    public function default(): string
    {
        return (string) $this->config->get('plans.default');
    }

    public function includes(string $plan, string $module): bool
    {
        return in_array($module, $this->plan($plan)['modules'] ?? [], true);
    }

    public function label(string $plan): string
    {
        return (string) ($this->plan($plan)['label'] ?? ucfirst($plan));
    }

    /**
     * Price of the plan per billing cycle (monthly or yearly), in billing.currency.
     */
    public function price(string $plan, string $cycle = 'monthly'): float
    {
        return (float) ($this->plan($plan)['prices'][$cycle] ?? 0);
    }

    /**
     * Plans with their label, modules, limits and prices, for the panels.
     *
     * @return list<array{key: string, label: string, modules: list<string>, limits: array<string, int|null>, prices: array<string, float>}>
     */
    public function catalog(): array
    {
        return array_map(fn (string $key): array => [
            'key' => $key,
            'label' => $this->label($key),
            'modules' => $this->plan($key)['modules'] ?? [],
            'limits' => $this->plan($key)['limits'] ?? [],
            'prices' => array_map('floatval', $this->plan($key)['prices'] ?? []),
        ], $this->names());
    }

    public function limit(string $plan, string $key): ?int
    {
        $limits = $this->plan($plan)['limits'] ?? [];

        return isset($limits[$key]) ? (int) $limits[$key] : null;
    }

    /**
     * @return array<string, array{label?: string, modules?: list<string>, limits?: array<string, int|null>, prices?: array<string, int|float>}>
     */
    private function all(): array
    {
        /** @var array<string, array{label?: string, modules?: list<string>, limits?: array<string, int|null>, prices?: array<string, int|float>}> */
        return $this->config->get('plans.plans', []);
    }

    /**
     * @return array{label?: string, modules?: list<string>, limits?: array<string, int|null>, prices?: array<string, int|float>}
     */
    private function plan(string $plan): array
    {
        return $this->all()[$plan] ?? [];
    }
}
