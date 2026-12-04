<?php

namespace App\Domain\Communications\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommunicationJourney extends Model
{
    use BelongsToTenant;

    protected $fillable = ['template_id', 'key', 'name', 'channel', 'anchor', 'offset_days', 'is_active', 'settings'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'offset_days' => 'integer', 'settings' => 'array'];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(CommunicationTemplate::class, 'template_id');
    }
}
