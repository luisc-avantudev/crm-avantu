<?php

namespace App\Domain\Tenancy\Queue;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;

/**
 * Carries the tenant context into every queued job, listener, mail and
 * notification, with no code in the job itself:
 *
 *  - when a job is dispatched, the current tenant_id goes into its payload;
 *  - when a worker picks it up, the context is set before it runs and the
 *    previous context is restored after (also for the sync queue).
 */
final class RestoreTenantForJobs
{
    public const PAYLOAD_KEY = 'tenant_id';

    /** @var list<Tenant|null> */
    private array $stack = [];

    public function __construct(private readonly TenantContext $context) {}

    public function register(Dispatcher $events): void
    {
        Queue::createPayloadUsing(fn () => [self::PAYLOAD_KEY => $this->context->id()]);

        $events->listen(JobProcessing::class, fn (JobProcessing $event) => $this->before($event->job));
        $events->listen(JobAttempted::class, fn () => $this->after());
    }

    private function before(Job $job): void
    {
        $this->stack[] = $this->context->tenant();

        $tenantId = $job->payload()[self::PAYLOAD_KEY] ?? null;

        $this->context->set($tenantId === null ? null : Tenant::query()->whereKey($tenantId)->firstOrFail());
    }

    private function after(): void
    {
        if ($this->stack !== []) {
            $this->context->set(array_pop($this->stack));
        }
    }
}
