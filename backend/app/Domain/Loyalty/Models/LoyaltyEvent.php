<?php

namespace App\Domain\Loyalty\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An invoice event received from eSuite, with the body as it came and what happened with it.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $source
 * @property string|null $invoice_number
 * @property string $payload
 * @property string $status
 * @property string|null $detail
 * @property CarbonImmutable|null $processed_at
 * @property Carbon|null $created_at
 */
class LoyaltyEvent extends Model
{
    use BelongsToTenant;

    public const RECEIVED = 'received';

    /** Points were recorded. */
    public const PROCESSED = 'processed';

    /** The invoice had already been recorded. */
    public const DUPLICATE = 'duplicate';

    /** No account has the invoice's document. */
    public const UNMATCHED = 'unmatched';

    /** Nothing to record: anonymous sale, voided or without points. */
    public const IGNORED = 'ignored';

    /** Someone has to look at it: unknown format, not enough points, voided after earning. */
    public const REVIEW = 'review';

    public const FAILED = 'failed';

    public const STATUSES = [self::RECEIVED, self::PROCESSED, self::DUPLICATE, self::UNMATCHED, self::IGNORED, self::REVIEW, self::FAILED];

    protected $fillable = ['source', 'invoice_number', 'payload', 'status', 'detail', 'processed_at'];

    /** @var array<string, mixed> */
    protected $attributes = ['source' => 'esuite', 'status' => self::RECEIVED];

    protected function casts(): array
    {
        return ['processed_at' => 'immutable_datetime'];
    }

    /** @return HasMany<LoyaltyMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(LoyaltyMovement::class, 'event_id');
    }

    public function canRetry(): bool
    {
        return ! in_array($this->status, [self::PROCESSED, self::DUPLICATE], true);
    }
}
