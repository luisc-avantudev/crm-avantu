<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    use BelongsToTenant;

    protected $fillable = ['source', 'external_id', 'sku', 'name', 'category', 'brand', 'presentation', 'recurrence_type', 'cycle_days', 'reminder_days', 'substitute_group', 'is_active', 'attributes'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'attributes' => 'array'];
    }
}
