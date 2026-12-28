<?php

namespace App\Domain\Loyalty\Http\Concerns;

use App\Domain\Loyalty\Support\LoyaltySettings;
use Illuminate\Support\Facades\Gate;
use Laravel\Pennant\Feature;

/** Points belong to the loyalty module and use the account and settings permissions. */
trait GuardsLoyalty
{
    private function guard(string $permission): void
    {
        abort_unless(Feature::active(LoyaltySettings::MODULE), 404);
        Gate::authorize($permission);
    }
}
