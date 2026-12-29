<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Accounts\Support\VerificationDigit;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Insights\Models\AccountScore;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $type
 * @property string $name
 * @property string|null $email
 * @property string|null $phone
 * @property array<string, mixed> $custom_fields
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $document_type
 * @property string|null $document_number
 * @property string|null $zone
 * @property string|null $document_key document_number without punctuation, worked out by PostgreSQL (read only)
 * @property string|null $verification_digit DIAN check digit, worked out from document_number
 * @property string|null $preferred_channel email, whatsapp, sms or phone
 */
class Account extends Model
{
    use BelongsToTenant;

    protected $fillable = ['type', 'name', 'email', 'phone', 'document_type', 'document_number', 'zone', 'preferred_channel', 'custom_fields'];

    public const CHANNELS = ['email', 'whatsapp', 'sms', 'phone'];

    protected function casts(): array
    {
        return ['custom_fields' => 'array'];
    }

    /** The check digit always follows the document; nobody types it. */
    protected static function booted(): void
    {
        static::saving(function (Account $account): void {
            $account->verification_digit = VerificationDigit::of($account->document_number);
        });
    }

    /** @return HasMany<Contact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    /** @return HasMany<AccountActivity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(AccountActivity::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<AccountProductCycle, $this> */
    public function productCycles(): HasMany
    {
        return $this->hasMany(AccountProductCycle::class);
    }

    /** @return HasOne<AccountScore, $this> */
    public function score(): HasOne
    {
        return $this->hasOne(AccountScore::class);
    }
}
