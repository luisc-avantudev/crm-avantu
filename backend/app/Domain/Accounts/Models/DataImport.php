<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int|null $uploaded_by
 * @property string $original_name
 * @property string $path
 * @property string $extension
 * @property list<string>|null $headers
 * @property array{account?: array<string, string|null>, contact?: array<string, string|null>, custom_fields?: array<string, string>}|null $mapping
 * @property string $status
 * @property int $total_rows
 * @property int $imported_rows
 * @property int $failed_rows
 * @property list<array<string, mixed>>|null $errors
 * @property CarbonImmutable|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class DataImport extends Model
{
    use BelongsToTenant;

    protected $fillable = ['uploaded_by', 'original_name', 'path', 'extension', 'headers', 'mapping', 'status', 'total_rows', 'imported_rows', 'failed_rows', 'errors', 'completed_at'];

    protected function casts(): array
    {
        return ['headers' => 'array', 'mapping' => 'array', 'errors' => 'array', 'completed_at' => 'immutable_datetime'];
    }
}
