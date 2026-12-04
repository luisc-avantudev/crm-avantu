<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** @property int $tenant_id @property int|null $uploaded_by @property string $path @property string $status @property array<string, mixed> $mapping @property array<string, mixed> $headers @property array<int, array{row: int, message: string}>|null $errors */
class DataImport extends Model
{
    use BelongsToTenant;

    protected $fillable = ['uploaded_by', 'original_name', 'path', 'extension', 'headers', 'mapping', 'status', 'total_rows', 'imported_rows', 'failed_rows', 'errors', 'completed_at'];

    protected function casts(): array
    {
        return ['headers' => 'array', 'mapping' => 'array', 'errors' => 'array', 'completed_at' => 'immutable_datetime'];
    }
}
