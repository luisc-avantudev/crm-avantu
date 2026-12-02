<?php

namespace App\Domain\Tenancy\Cache;

use App\Domain\Tenancy\Exceptions\MissingTenantContext;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\Store;
use LogicException;

/**
 * Cache store that prefixes every key with `t:{tenant_id}:`.
 *
 *     Cache::store('tenant')->remember('dashboard', 60, fn () => ...);
 *
 * It wraps the application's store (Redis in production) and throws when
 * there is no tenant context, so a key can never be shared by accident.
 */
final readonly class TenantStore implements Store
{
    public function __construct(
        private Store $store,
        private TenantContext $context,
    ) {}

    public static function prefixFor(int $tenantId): string
    {
        return "t:{$tenantId}:";
    }

    public function get($key): mixed
    {
        return $this->store->get($this->key($key));
    }

    /**
     * @param  array<int, string>  $keys
     * @return array<string, mixed>
     */
    public function many(array $keys): array
    {
        $values = $this->store->many(array_map($this->key(...), $keys));
        $result = [];

        foreach ($keys as $key) {
            $result[$key] = $values[$this->key($key)] ?? null;
        }

        return $result;
    }

    public function put($key, $value, $seconds): bool
    {
        return $this->store->put($this->key($key), $value, $seconds);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function putMany(array $values, $seconds): bool
    {
        $prefixed = [];

        foreach ($values as $key => $value) {
            $prefixed[$this->key($key)] = $value;
        }

        return $this->store->putMany($prefixed, $seconds);
    }

    public function increment($key, $value = 1): int|bool
    {
        return $this->store->increment($this->key($key), $value);
    }

    public function decrement($key, $value = 1): int|bool
    {
        return $this->store->decrement($this->key($key), $value);
    }

    public function forever($key, $value): bool
    {
        return $this->store->forever($this->key($key), $value);
    }

    public function forget($key): bool
    {
        return $this->store->forget($this->key($key));
    }

    public function flush(): bool
    {
        throw new LogicException('The tenant cache cannot be flushed: it shares the store with every other tenant.');
    }

    public function getPrefix(): string
    {
        return $this->store->getPrefix().self::prefixFor($this->tenantId());
    }

    public function touch($key, $seconds): bool
    {
        $value = $this->get($key);

        return $value !== null && $this->put($key, $value, $seconds);
    }

    private function key(string|int $key): string
    {
        return self::prefixFor($this->tenantId()).$key;
    }

    private function tenantId(): int
    {
        return $this->context->id() ?? throw MissingTenantContext::for('the tenant cache');
    }
}
