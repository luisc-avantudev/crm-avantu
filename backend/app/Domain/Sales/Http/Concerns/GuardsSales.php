<?php

namespace App\Domain\Sales\Http\Concerns;

use App\Domain\Identity\Permissions;
use Illuminate\Support\Facades\Gate;
use Laravel\Pennant\Feature;

/** B2B sales belong to the b2b module and use the account permissions. */
trait GuardsSales
{
    private function guard(bool $manage = false): void
    {
        abort_unless(Feature::active('b2b'), 404);
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);
    }
}
