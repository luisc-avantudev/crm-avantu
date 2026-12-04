<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $source
 * @property string|null $external_id
 * @property string|null $sku
 * @property string $name
 * @property string|null $category
 * @property string|null $brand
 * @property string|null $presentation
 * @property string $recurrence_type
 * @property int|null $cycle_days
 * @property int|null $reminder_days
 * @property string|null $substitute_group
 * @property bool $is_active
 * @property array<string, mixed> $attributes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Product extends Model
{
    use BelongsToTenant;

    protected $fillable = ['source', 'external_id', 'sku', 'name', 'category', 'brand', 'presentation', 'recurrence_type', 'cycle_days', 'reminder_days', 'substitute_group', 'is_active', 'attributes'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'attributes' => 'array'];
    }

    /** @return HasMany<OrderItem, $this> */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
}
