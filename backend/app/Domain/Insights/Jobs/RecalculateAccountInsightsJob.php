<?php

namespace App\Domain\Insights\Jobs;

use App\Domain\Insights\Actions\RecalculateAccountInsights;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Laravel\Pennant\Feature;

class RecalculateAccountInsightsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** @param list<int>|null $accountIds */
    public function __construct(public int $tenantId, public ?array $accountIds = null) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [new WithoutOverlapping('insights:'.$this->tenantId)];
    }

    public function handle(RecalculateAccountInsights $action): void
    {
        if (Feature::active('b2c') || Feature::active('b2b')) {
            $action->handle($this->accountIds);
        }
    }
}
