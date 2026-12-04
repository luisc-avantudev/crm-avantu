<?php

namespace App\Domain\Insights\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $segment_id
 * @property int $account_id
 * @property CarbonImmutable $entered_at
 * @property CarbonImmutable|null $exited_at
 * @property array<string, mixed> $snapshot
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SegmentMembership extends Model
{
    use BelongsToTenant;

    protected $fillable = ['segment_id', 'account_id', 'entered_at', 'exited_at', 'snapshot'];

    protected function casts(): array
    {
        return ['entered_at' => 'immutable_datetime', 'exited_at' => 'immutable_datetime', 'snapshot' => 'array'];
    }

    /** @return BelongsTo<Segment, $this> */
    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
