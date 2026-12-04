<?php

namespace App\Domain\Repurchase\Http\Concerns;

use App\Domain\Identity\Permissions;
use Illuminate\Support\Facades\Gate;
use Laravel\Pennant\Feature;

/** Repurchase belongs to the B2C module and uses the account permissions. */
trait GuardsRepurchase
{
    private function guard(bool $manage = false): void
    {
        abort_unless(Feature::active('b2c'), 404);
        Gate::authorize($manage ? Permissions::ACCOUNTS_MANAGE : Permissions::ACCOUNTS_VIEW);
    }
}
