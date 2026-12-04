<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
