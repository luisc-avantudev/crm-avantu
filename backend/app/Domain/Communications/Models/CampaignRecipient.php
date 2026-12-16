<?php

namespace App\Domain\Communications\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Who was in a campaign's audience when it was built: a recipient (in the CSV, row
 * `row_number`) or a control-group account that receives nothing.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $campaign_id
 * @property int|null $account_id
 * @property int|null $contact_id
 * @property string $address
 * @property bool $is_holdout
 * @property int|null $row_number
 * @property string|null $bridge_recipient_id
 * @property string $status
 * @property string|null $provider_status
 * @property string|null $error
 * @property string|null $charged_cost
 * @property array<string, string> $values
 */
class CampaignRecipient extends Model
{
    use BelongsToTenant;

    protected $fillable = ['campaign_id', 'account_id', 'contact_id', 'address', 'is_holdout', 'row_number', 'bridge_recipient_id', 'status', 'provider_status', 'error', 'charged_cost', 'values'];

    protected function casts(): array
    {
        return ['is_holdout' => 'boolean', 'row_number' => 'integer', 'values' => 'array'];
    }

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }
}
