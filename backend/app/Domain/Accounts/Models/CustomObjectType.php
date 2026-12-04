<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $key
 * @property string $label
 * @property string $plural_label
 * @property bool $is_catalog
 * @property list<array{key: string, label: string, type: string, required?: bool, options?: list<string>, formula?: array<string, mixed>}> $fields
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CustomObjectType extends Model
{
    use BelongsToTenant;

    protected $fillable = ['key', 'label', 'plural_label', 'is_catalog', 'fields'];

    protected function casts(): array
    {
        return ['is_catalog' => 'boolean', 'fields' => 'array'];
    }

    /** @return HasMany<CustomRecord, $this> */
    public function records(): HasMany
    {
        return $this->hasMany(CustomRecord::class, 'object_type_id');
    }
}
