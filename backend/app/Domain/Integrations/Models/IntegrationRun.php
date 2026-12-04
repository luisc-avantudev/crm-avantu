<?php

namespace App\Domain\Integrations\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $operation
 * @property string|null $source
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 * @property int $read
 * @property int $created
 * @property int $updated
 * @property int $failed
 * @property list<array<string, mixed>> $errors
 */
class IntegrationRun extends Model
{
    use BelongsToTenant;

    protected $fillable = ['operation', 'source', 'started_at', 'finished_at', 'read', 'created', 'updated', 'failed', 'errors'];

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime', 'errors' => 'array'];
    }
}
