<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $entity_type
 * @property string $key
 * @property string $label
 * @property string $type
 * @property bool $is_required
 * @property bool $is_active
 * @property list<string> $options
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class FieldDefinition extends Model
{
    use BelongsToTenant;

    protected $fillable = ['entity_type', 'key', 'label', 'type', 'is_required', 'is_active', 'options', 'position'];

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'is_active' => 'boolean',
            'options' => 'array',
            'position' => 'integer',
        ];
    }
}
