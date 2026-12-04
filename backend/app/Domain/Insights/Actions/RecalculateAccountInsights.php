<?php

namespace App\Domain\Insights\Actions;

use App\Domain\Insights\Models\Segment;

final class RecalculateAccountInsights
{
    /** @param list<int>|null $accountIds */
    public function handle(?array $accountIds = null): void
    {
        app(RecalculateAccountProductCycles::class)->handle($accountIds);
        app(RecalculateAccountScores::class)->handle($accountIds);
        foreach (Segment::query()->where('is_active', true)->get() as $segment) {
            app(EvaluateSegment::class)->handle($segment, $accountIds);
        }
    }
}
