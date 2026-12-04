<?php

namespace App\Domain\Accounts\Models;

use App\Domain\Insights\Models\Segment;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Timeline entry of an account: note, call, email, meeting or task. Tasks of
 * the commercial inbox also carry a queue, an advisor and the contact outcome.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $account_id
 * @property int|null $actor_id
 * @property int|null $assigned_to
 * @property int|null $product_id
 * @property int|null $segment_id
 * @property string|null $channel
 * @property string|null $queue
 * @property string|null $outcome
 * @property string|null $outcome_note
 * @property string|null $source_key
 * @property string $type
 * @property string $title
 * @property string|null $description
 * @property CarbonImmutable $occurred_at
 * @property CarbonImmutable|null $due_at
 * @property CarbonImmutable|null $completed_at
 * @property float|string|null $account_priority only when selected by the inbox query
 * @property-read Account|null $account
 * @property-read User|null $actor
 * @property-read User|null $assignee
 * @property-read Product|null $product
 * @property-read Segment|null $segment
 */
class AccountActivity extends Model
{
    use BelongsToTenant;

    protected $fillable = ['account_id', 'actor_id', 'assigned_to', 'product_id', 'segment_id', 'channel', 'queue', 'outcome', 'outcome_note', 'source_key', 'type', 'title', 'description', 'occurred_at', 'due_at', 'completed_at'];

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

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<Segment, $this> */
    public function segment(): BelongsTo
    {
        return $this->belongsTo(Segment::class);
    }
}
