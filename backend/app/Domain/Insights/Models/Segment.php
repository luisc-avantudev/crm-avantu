<?php

namespace App\Domain\Insights\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Segment extends Model
{
    use BelongsToTenant;

    protected $fillable = ['key', 'name', 'description', 'rules', 'is_active', 'evaluated_at'];

    protected function casts(): array
    {
        return ['rules' => 'array', 'is_active' => 'boolean', 'evaluated_at' => 'immutable_datetime'];
    }

    /** @return HasMany<SegmentMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(SegmentMembership::class);
    }
}
