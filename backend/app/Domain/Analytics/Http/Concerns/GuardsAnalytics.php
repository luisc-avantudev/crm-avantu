<?php

namespace App\Domain\Analytics\Http\Concerns;

use App\Domain\Identity\Permissions;
use Illuminate\Support\Facades\Gate;
use Laravel\Pennant\Feature;

/** Analytics is its own module (plan feature "analytics") and uses the account permissions. */
trait GuardsAnalytics
{
    private function guard(bool $manage = false): void
    {
        abort_unless(Feature::active('analytics'), 404);
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);
    }
}
