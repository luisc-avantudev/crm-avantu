<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property int $id @property int $tenant_id @property int $account_id */
class Contact extends Model
{
    use BelongsToTenant;

    protected $fillable = ['account_id', 'first_name', 'last_name', 'email', 'phone', 'job_title', 'is_primary'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<ContactCommunicationPreference, $this> */
    public function communicationPreferences(): HasMany
    {
        return $this->hasMany(ContactCommunicationPreference::class);
    }
}
