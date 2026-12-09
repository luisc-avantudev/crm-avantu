<?php

namespace App\Domain\Integrations\Jobs;

use App\Domain\Integrations\Actions\SyncFromEsuite;
use App\Domain\Integrations\Models\Integration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/** "Sincronizar ahora" from the integrations screen. Same work as `esuite:sync`. */
class SyncFromEsuiteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Long first loads: the invoice walk can take a while. */
    public int $timeout = 1800;

    public int $tries = 1;

    /** @param list<string> $parts */
    public function __construct(public int $tenantId, public array $parts = SyncFromEsuite::PARTS) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('esuite-sync:'.$this->tenantId))->dontRelease()->expireAfter(1800)];
    }

    public function handle(SyncFromEsuite $sync): void
    {
        $integration = Integration::query()->where('provider', 'esuite')->where('status', 'active')->first();
        if ($integration !== null) {
            $sync->handle($integration, $this->parts);
        }
    }
}
