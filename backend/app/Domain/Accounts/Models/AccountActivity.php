<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Insights\Models\Segment;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** @property int $tenant_id @property int $account_id @property int|null $actor_id @property string $type @property string $title @property string|null $description @property \Illuminate\Support\Carbon $occurred_at @property \Illuminate\Support\Carbon|null $due_at @property \Illuminate\Support\Carbon|null $completed_at */
class AccountActivity extends Model
{
    use BelongsToTenant;

    protected $fillable = ['account_id', 'actor_id', 'assigned_to', 'product_id', 'segment_id', 'channel', 'outcome', 'outcome_note', 'source_key', 'type', 'title', 'description', 'occurred_at', 'due_at', 'completed_at'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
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

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class);
    }
}
