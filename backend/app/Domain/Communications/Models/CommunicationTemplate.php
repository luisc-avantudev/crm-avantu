<?php

namespace App\Domain\Communications\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $key
 * @property string $name
 * @property string $channel
 * @property string|null $subject
 * @property string $body
 * @property bool $is_active
 */
class CommunicationTemplate extends Model
{
    use BelongsToTenant;

    protected $fillable = ['key', 'name', 'channel', 'subject', 'body', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
