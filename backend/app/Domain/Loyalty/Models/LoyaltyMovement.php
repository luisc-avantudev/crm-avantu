<?php

namespace App\Domain\Loyalty\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A line of an account's points history. Never edited or deleted: a mistake is
 * fixed with an `adjust` movement.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $account_id
 * @property string $type
 * @property int $points signed: negative takes from the balance
 * @property string $source manual | esuite
 * @property string|null $invoice_number
 * @property string|null $purchase_amount
 * @property int|null $reward_id
 * @property string|null $reward_name
 * @property int|null $event_id
 * @property int|null $actor_id
 * @property string|null $note
 * @property CarbonImmutable $occurred_at
 * @property-read Account|null $account
 * @property-read User|null $actor
 */
class LoyaltyMovement extends Model
{
    use BelongsToTenant;

    public const EARN = 'earn';

    public const REDEEM = 'redeem';

    public const ADJUST = 'adjust';

    public const TYPES = [self::EARN, self::REDEEM, self::ADJUST];

    protected $fillable = ['account_id', 'type', 'points', 'source', 'invoice_number', 'purchase_amount', 'reward_id', 'reward_name', 'event_id', 'actor_id', 'note', 'occurred_at'];

    protected function casts(): array
    {
        return ['points' => 'integer', 'purchase_amount' => 'decimal:2', 'occurred_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public static function balanceOf(int $accountId): int
    {
        return (int) self::query()->where('account_id', $accountId)->sum('points');
    }

    /** One way to write an invoice number, so "fe-10 " and "FE-10" are the same invoice. */
    public static function normalizeInvoice(?string $number): ?string
    {
        $number = mb_strtoupper(trim((string) $number));

        return $number === '' ? null : mb_substr($number, 0, 100);
    }
}
