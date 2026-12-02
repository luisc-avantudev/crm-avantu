<?php

namespace App\Domain\Identity\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Spatie\Permission\Models\Role as BaseRole;

/**
 * A tenant's role. Roles always belong to one tenant (spatie "teams").
 *
 * @property int $tenant_id
 */
class Role extends BaseRole
{
    use BelongsToTenant;
}
