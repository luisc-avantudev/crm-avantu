<?php

namespace App\Domain\Loyalty\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Something points are redeemed for ("premio"). Turned off instead of deleted: the history points to it.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property int $points
 * @property string|null $value
 * @property string|null $product_code code in eSuite; an invoice line with it and no charge redeems the reward
 * @property bool $is_active
 */
class LoyaltyReward extends Model
{
    use BelongsToTenant;

    protected $fillable = ['name', 'points', 'value', 'product_code', 'is_active'];

    protected function casts(): array
    {
        return ['points' => 'integer', 'value' => 'decimal:2', 'is_active' => 'boolean'];
    }
}
