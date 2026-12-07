<?php

namespace App\Domain\Communications\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reminder sent a number of days before (negative), on or after a purchase-cycle date.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $template_id
 * @property string $key
 * @property string $name
 * @property string $channel
 * @property string $anchor next_estimated_at | reminder_at
 * @property int $offset_days
 * @property bool $is_active
 * @property array{segment_id?: int|null, holdout_percent?: int, conversion_window_days?: int} $settings
 * @property-read CommunicationTemplate|null $template
 */
class CommunicationJourney extends Model
{
    use BelongsToTenant;

    public const ANCHORS = ['next_estimated_at', 'reminder_at'];

    protected $fillable = ['template_id', 'key', 'name', 'channel', 'anchor', 'offset_days', 'is_active', 'settings'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'offset_days' => 'integer', 'settings' => 'array'];
    }

    /** @return BelongsTo<CommunicationTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(CommunicationTemplate::class, 'template_id');
    }
}
