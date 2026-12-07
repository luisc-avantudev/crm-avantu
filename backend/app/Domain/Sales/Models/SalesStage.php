<?php

namespace App\Domain\Sales\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A stage of a pipeline with its win probability. Open stages are the
 * columns of the board; each pipeline also has one won and one lost stage.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $pipeline_id
 * @property string $name
 * @property string $kind open, won or lost
 * @property int $probability 0–100
 * @property int $position
 */
class SalesStage extends Model
{
    use BelongsToTenant;

    public const OPEN = 'open';

    public const WON = 'won';

    public const LOST = 'lost';

    public const KINDS = [self::OPEN, self::WON, self::LOST];

    protected $fillable = ['pipeline_id', 'name', 'kind', 'probability', 'position'];

    protected function casts(): array
    {
        return ['probability' => 'integer', 'position' => 'integer'];
    }

    /** @return BelongsTo<SalesPipeline, $this> */
    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(SalesPipeline::class, 'pipeline_id');
    }

    /** @return HasMany<Opportunity, $this> */
    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class, 'stage_id');
    }
}
