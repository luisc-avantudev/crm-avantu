<?php

namespace App\Domain\Analytics\Jobs;

use App\Domain\Analytics\Actions\RefreshAnalytics;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Laravel\Pennant\Feature;

/**
 * Rebuilds the tenant's analytics in the background. The tenant context
 * travels in the job payload (RestoreTenantForJobs); one refresh per tenant at a time.
 */
class RefreshAnalyticsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public function __construct(public int $tenantId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('analytics:'.$this->tenantId))->dontRelease()];
    }

    public function handle(RefreshAnalytics $refresh): void
    {
        if (Feature::active('analytics')) {
            $refresh->handle();
        }
    }
}
