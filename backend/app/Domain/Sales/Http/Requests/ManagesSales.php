<?php

namespace App\Domain\Sales\Http\Requests;

use App\Domain\Identity\Permissions;
use Laravel\Pennant\Feature;

/** Write requests of the sales module: the b2b module must be on and the user able to manage accounts. */
trait ManagesSales
{
    public function authorize(): bool
    {
        abort_unless(Feature::active('b2b'), 404);

        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }
}
