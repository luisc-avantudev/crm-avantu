<?php

namespace Tests\Support;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Records which tenant was current while the job ran.
 */
class RecordsTenantJob implements ShouldQueue
{
    use Queueable;

    /** @var list<int|null> */
    public static array $seen = [];

    public function handle(TenantContext $context): void
    {
        self::$seen[] = $context->id();

        IsolationProbe::query()->create(['name' => 'from job']);
    }
}
