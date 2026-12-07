<?php

namespace App\Domain\Sales\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A deal with an account, moving through the stages of a pipeline. Its
 * status follows the kind of its stage (open, won, lost).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $account_id
 * @property int|null $contact_id
 * @property int $pipeline_id
 * @property int $stage_id
 * @property int|null $owner_id
 * @property string $name
 * @property string $amount
 * @property string $currency
 * @property CarbonImmutable|null $expected_close_date
 * @property string $status
 * @property string|null $lost_reason
 * @property CarbonImmutable|null $closed_at
 * @property CarbonImmutable|null $stage_changed_at
 * @property string $source manual, lead, repurchase or api
 * @property string|null $source_key
 * @property int|null $lead_id
 * @property string|null $notes
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account|null $account
 * @property-read Contact|null $contact
 * @property-read SalesStage|null $stage
 * @property-read SalesPipeline|null $pipeline
 * @property-read User|null $owner
 */
class Opportunity extends Model
{
    use BelongsToTenant;

    public const SOURCES = ['manual', 'lead', 'repurchase', 'api'];

    protected $fillable = ['account_id', 'contact_id', 'pipeline_id', 'stage_id', 'owner_id', 'name', 'amount', 'currency', 'expected_close_date', 'status', 'lost_reason', 'closed_at', 'stage_changed_at', 'source', 'source_key', 'lead_id', 'notes', 'position'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expected_close_date' => 'immutable_date',
            'closed_at' => 'immutable_datetime',
            'stage_changed_at' => 'immutable_datetime',
            'position' => 'integer',
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<SalesPipeline, $this> */
    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(SalesPipeline::class, 'pipeline_id');
    }

    /** @return BelongsTo<SalesStage, $this> */
    public function stage(): BelongsTo
    {
        return $this->belongsTo(SalesStage::class, 'stage_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<Quote, $this> */
    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }
}
