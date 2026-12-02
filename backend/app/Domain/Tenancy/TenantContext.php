<?php

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Events\TenantContextChanged;
use App\Domain\Tenancy\Exceptions\MissingTenantContext;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;

/**
 * The tenant the current request, job or command is working for.
 *
 * Setting the context also sets `app.tenant_id` on the application's
 * database connection, which is what the RLS policies read. It is reset
 * (to an empty value, which no policy matches) when the context is cleared.
 */
final class TenantContext
{
    /**
     * PostgreSQL setting read by every RLS policy.
     */
    public const SETTING = 'app.tenant_id';

    private const IN_FAILED_TRANSACTION = '25P02';

    private ?Tenant $tenant = null;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly Dispatcher $events,
    ) {}

    public function set(?Tenant $tenant): void
    {
        $previous = $this->tenant;
        $this->tenant = $tenant;

        $this->applyTo($this->db->connection());

        $this->events->dispatch(new TenantContextChanged($tenant, $previous));
    }

    public function forget(): void
    {
        $this->set(null);
    }

    public function tenant(): ?Tenant
    {
        return $this->tenant;
    }

    public function id(): ?int
    {
        $key = $this->tenant?->getKey();

        return $key === null ? null : (int) $key;
    }

    public function check(): bool
    {
        return $this->tenant !== null;
    }

    public function getOrFail(string $what = 'tenant-owned data'): Tenant
    {
        return $this->tenant ?? throw MissingTenantContext::for($what);
    }

    /**
     * Run a callback as the given tenant and restore the previous context after.
     *
     * @template TReturn
     *
     * @param  callable(Tenant): TReturn  $callback
     * @return TReturn
     */
    public function run(Tenant $tenant, callable $callback): mixed
    {
        $previous = $this->tenant;
        $this->set($tenant);

        try {
            return $callback($tenant);
        } finally {
            $this->set($previous);
        }
    }

    /**
     * Run a callback once per operational tenant (for commands and scheduled tasks).
     *
     * @param  callable(Tenant): mixed  $callback
     * @param  list<int|string>|null  $only  tenant ids or slugs; null means every tenant
     */
    public function each(callable $callback, ?array $only = null): int
    {
        $count = 0;
        $query = Tenant::query()->where('status', '!=', TenantStatus::Suspended->value);

        if ($only !== null) {
            $slugs = array_map(strval(...), $only);
            $ids = array_values(array_filter($slugs, ctype_digit(...)));
            $query->where(fn ($query) => $query->whereIn('slug', $slugs)->orWhereIn('id', $ids));
        }

        $query->orderBy('id')
            ->each(function (Tenant $tenant) use ($callback, &$count) {
                $this->run($tenant, $callback);
                $count++;
            });

        return $count;
    }

    /**
     * Write the current tenant into a database connection's session.
     */
    public function applyTo(Connection $connection): void
    {
        try {
            $connection->statement(
                'SELECT set_config(?, ?, false)',
                [self::SETTING, $this->tenant === null ? '' : (string) $this->id()],
            );
        } catch (QueryException $e) {
            // Inside a transaction that already failed nothing can run until it
            // is rolled back; the provider re-applies the context after the
            // rollback (TransactionRolledBack). Let the original error surface.
            if ($e->getCode() !== self::IN_FAILED_TRANSACTION) {
                throw $e;
            }
        }
    }
}
