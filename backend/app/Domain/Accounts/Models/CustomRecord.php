<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $object_type_id
 * @property int|null $account_id
 * @property array<string, mixed> $data
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CustomRecord extends Model
{
    use BelongsToTenant;

    protected $fillable = ['object_type_id', 'account_id', 'data'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    /** @return BelongsTo<CustomObjectType, $this> */
    public function objectType(): BelongsTo
    {
        return $this->belongsTo(CustomObjectType::class, 'object_type_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
