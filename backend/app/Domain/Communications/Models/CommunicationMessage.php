<?php

namespace App\Domain\Communications\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\Product;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message for one contact: its dedupe_key makes scheduling idempotent.
 *
 * Status: scheduled (sending paused) · simulated (test mode) · queued · sent ·
 * delivered · replied · suppressed (with suppression_reason) · failed.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $account_id
 * @property int|null $contact_id
 * @property int|null $journey_id
 * @property int|null $template_id
 * @property int|null $product_id
 * @property string $channel
 * @property string $status
 * @property string $dedupe_key
 * @property CarbonImmutable|null $anchor_order_at
 * @property CarbonImmutable $scheduled_at
 * @property CarbonImmutable|null $sent_at
 * @property string|null $provider_message_id
 * @property string|null $suppression_reason
 * @property string|null $error
 * @property array<string, mixed> $metadata
 * @property-read Account|null $account
 * @property-read Contact|null $contact
 * @property-read CommunicationTemplate|null $template
 * @property-read CommunicationJourney|null $journey
 * @property-read Product|null $product
 */
class CommunicationMessage extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['scheduled', 'simulated', 'queued', 'sent', 'delivered', 'replied', 'suppressed', 'failed'];

    /** Statuses that are final: nothing changes them again except a provider webhook. */
    public const FINAL = ['sent', 'delivered', 'replied', 'suppressed'];

    protected $fillable = ['account_id', 'contact_id', 'journey_id', 'template_id', 'product_id', 'channel', 'status', 'dedupe_key', 'anchor_order_at', 'scheduled_at', 'sent_at', 'provider_message_id', 'suppression_reason', 'error', 'metadata'];

    protected function casts(): array
    {
        return ['anchor_order_at' => 'immutable_datetime', 'scheduled_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime', 'metadata' => 'array'];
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

    /** @return BelongsTo<CommunicationTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(CommunicationTemplate::class, 'template_id');
    }

    /** @return BelongsTo<CommunicationJourney, $this> */
    public function journey(): BelongsTo
    {
        return $this->belongsTo(CommunicationJourney::class, 'journey_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
