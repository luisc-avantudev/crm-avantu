<?php

namespace App\Domain\Communications\Http\Concerns;

use App\Domain\Identity\Permissions;
use Illuminate\Support\Facades\Gate;
use Laravel\Pennant\Feature;

/** Communications belong to the B2C module and use the account permissions. */
trait GuardsCommunications
{
    private function guard(bool $manage = false): void
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);
    }
}
