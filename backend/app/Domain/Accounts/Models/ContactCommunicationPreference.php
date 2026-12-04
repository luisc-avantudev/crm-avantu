<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $account_id
 * @property int $contact_id
 * @property string $channel
 * @property bool $is_allowed
 * @property string $consent_status
 * @property CarbonImmutable|null $consented_at
 * @property string|null $consent_source
 * @property string|null $legal_basis
 * @property array<string, mixed> $preferences
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ContactCommunicationPreference extends Model
{
    use BelongsToTenant;

    protected $fillable = ['account_id', 'contact_id', 'channel', 'is_allowed', 'consent_status', 'consented_at', 'consent_source', 'legal_basis', 'preferences'];

    protected function casts(): array
    {
        return ['is_allowed' => 'boolean', 'consented_at' => 'immutable_datetime', 'preferences' => 'array'];
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
