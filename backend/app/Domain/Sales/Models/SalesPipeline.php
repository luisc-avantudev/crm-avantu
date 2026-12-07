<?php

namespace App\Domain\Sales\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A sales pipeline: an ordered list of stages. Every tenant with the B2B
 * module has a default one (created on first use, see EnsureDefaultPipeline).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $name
 * @property bool $is_default
 * @property int $position
 * @property-read Collection<int, SalesStage> $stages
 */
class SalesPipeline extends Model
{
    use BelongsToTenant;

    protected $fillable = ['name', 'is_default', 'position'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'position' => 'integer'];
    }

    /** @return HasMany<SalesStage, $this> */
    public function stages(): HasMany
    {
        return $this->hasMany(SalesStage::class, 'pipeline_id')->orderBy('position')->orderBy('id');
    }

    public function firstOpenStage(): ?SalesStage
    {
        return $this->stages()->where('kind', SalesStage::OPEN)->first();
    }

    public function stageOfKind(string $kind): ?SalesStage
    {
        return $this->stages()->where('kind', $kind)->first();
    }
}
