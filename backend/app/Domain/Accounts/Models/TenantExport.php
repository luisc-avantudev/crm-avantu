<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** @property int $tenant_id @property int|null $requested_by @property string|null $path @property string $status */
class TenantExport extends Model
{
    use BelongsToTenant;

    protected $fillable = ['requested_by', 'path', 'status', 'error', 'completed_at'];

    protected function casts(): array
    {
        return ['completed_at' => 'immutable_datetime'];
    }
}
