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

    public function limit(string $plan, string $key): ?int
    {
        $limits = $this->plan($plan)['limits'] ?? [];

        return isset($limits[$key]) ? (int) $limits[$key] : null;
    }

    /**
     * @return array<string, array{modules?: list<string>, limits?: array<string, int|null>}>
     */
    private function all(): array
    {
        /** @var array<string, array{modules?: list<string>, limits?: array<string, int|null>}> */
        return $this->config->get('plans.plans', []);
    }

    /**
     * @return array{modules?: list<string>, limits?: array<string, int|null>}
     */
    private function plan(string $plan): array
    {
        return $this->all()[$plan] ?? [];
    }
}
