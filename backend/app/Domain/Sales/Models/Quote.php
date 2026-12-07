<?php

namespace App\Domain\Sales\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\Order;
use App\Domain\Accounts\Models\PriceList;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A quote for an account: lines with list price, discount and tax. Only a
 * draft can be edited; once accepted it becomes an order (OrderSink).
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $number
 * @property int|null $opportunity_id
 * @property int $account_id
 * @property int|null $contact_id
 * @property int|null $price_list_id
 * @property string $status draft, sent, accepted, rejected or expired
 * @property string $currency
 * @property CarbonImmutable $issued_on
 * @property CarbonImmutable|null $valid_until
 * @property string|null $notes
 * @property string|null $terms
 * @property string $subtotal
 * @property string $discount_total
 * @property string $tax_total
 * @property string $total
 * @property CarbonImmutable|null $sent_at
 * @property string|null $sent_to
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $rejected_at
 * @property string|null $rejection_reason
 * @property int|null $order_id
 * @property string|null $erp_reference
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Account|null $account
 * @property-read Contact|null $contact
 * @property-read Opportunity|null $opportunity
 * @property-read PriceList|null $priceList
 * @property-read Order|null $order
 * @property-read User|null $creator
 * @property-read Collection<int, QuoteItem> $items
 */
class Quote extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['draft', 'sent', 'accepted', 'rejected', 'expired'];

    protected $fillable = ['number', 'opportunity_id', 'account_id', 'contact_id', 'price_list_id', 'status', 'currency', 'issued_on', 'valid_until', 'notes', 'terms', 'subtotal', 'discount_total', 'tax_total', 'total', 'sent_at', 'sent_to', 'accepted_at', 'rejected_at', 'rejection_reason', 'order_id', 'erp_reference', 'created_by'];

    protected function casts(): array
    {
        return [
            'issued_on' => 'immutable_date', 'valid_until' => 'immutable_date',
            'subtotal' => 'decimal:2', 'discount_total' => 'decimal:2', 'tax_total' => 'decimal:2', 'total' => 'decimal:2',
            'sent_at' => 'immutable_datetime', 'accepted_at' => 'immutable_datetime', 'rejected_at' => 'immutable_datetime',
        ];
    }

    public function isEditable(): bool
    {
        return $this->status === 'draft';
    }

    /** A sent quote past its validity date counts as expired, even before the nightly job marks it. */
    public function effectiveStatus(): string
    {
        if ($this->status === 'sent' && $this->valid_until !== null && $this->valid_until->endOfDay()->isPast()) {
            return 'expired';
        }

        return $this->status;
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

    /** @return BelongsTo<Opportunity, $this> */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    /** @return BelongsTo<PriceList, $this> */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<QuoteItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class)->orderBy('position')->orderBy('id');
    }
}
