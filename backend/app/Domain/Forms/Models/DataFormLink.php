<?php

namespace App\Domain\Forms\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The personal link of one account to a form. Its random token is what identifies
 * the customer: the link is never shared between accounts.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $form_id
 * @property int $account_id
 * @property int|null $contact_id
 * @property string $token
 * @property string $source campaign | journey | manual
 * @property int|null $campaign_id
 * @property int|null $message_id
 * @property Carbon $expires_at
 * @property Carbon|null $opened_at
 * @property Carbon|null $verified_at
 * @property Carbon|null $submitted_at
 * @property int $submissions
 * @property int $failed_attempts
 * @property Carbon|null $locked_at
 * @property Carbon|null $revoked_at
 * @property string|null $session_hash
 * @property Carbon|null $session_expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read DataForm $form
 * @property-read Account $account
 */
class DataFormLink extends Model
{
    use BelongsToTenant;

    /** Wrong answers to the check before the link locks. */
    public const MAX_ATTEMPTS = 5;

    /** Minutes the customer can fill the form after passing the check. */
    public const SESSION_MINUTES = 30;

    public const TOKEN_LENGTH = 32;

    protected $fillable = ['form_id', 'account_id', 'contact_id', 'token', 'source', 'campaign_id', 'message_id', 'expires_at', 'opened_at', 'verified_at', 'submitted_at', 'submissions', 'failed_attempts', 'locked_at', 'revoked_at', 'session_hash', 'session_expires_at'];

    protected $hidden = ['session_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime', 'opened_at' => 'datetime', 'verified_at' => 'datetime', 'submitted_at' => 'datetime',
            'locked_at' => 'datetime', 'revoked_at' => 'datetime', 'session_expires_at' => 'datetime',
            'submissions' => 'integer', 'failed_attempts' => 'integer',
        ];
    }

    /** @return BelongsTo<DataForm, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(DataForm::class, 'form_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** open | expired | locked | revoked */
    public function state(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->locked_at !== null => 'locked',
            $this->expires_at->isPast() => 'expired',
            default => 'open',
        };
    }

    public function usable(): bool
    {
        return $this->state() === 'open';
    }
}
