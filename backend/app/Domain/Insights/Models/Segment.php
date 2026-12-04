<?php

namespace App\Domain\Insights\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property array{operator?: string, conditions?: list<array{field: string, operator: string, value?: string|null}>} $rules
 * @property bool $is_active
 * @property CarbonImmutable|null $evaluated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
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
