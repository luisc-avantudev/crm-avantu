<?php

namespace App\Domain\Sales\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A prospect before it becomes a customer: captured from the web form, the
 * public API, a file import or by hand, and converted into an account, a
 * contact and (optionally) an opportunity.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $source form, api, import or manual
 * @property string|null $source_detail
 * @property string|null $external_id
 * @property string $status new, contacted, qualified, disqualified or converted
 * @property string $name
 * @property string|null $company
 * @property string|null $job_title
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $document_type
 * @property string|null $document_number
 * @property string|null $estimated_value
 * @property string|null $notes
 * @property int|null $owner_id
 * @property string|null $disqualified_reason
 * @property int|null $account_id
 * @property int|null $contact_id
 * @property int|null $opportunity_id
 * @property CarbonImmutable|null $converted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $owner
 * @property-read Account|null $account
 * @property-read Contact|null $contact
 * @property-read Opportunity|null $opportunity
 */
class Lead extends Model
{
    use BelongsToTenant;

    public const SOURCES = ['form', 'api', 'import', 'manual'];

    public const STATUSES = ['new', 'contacted', 'qualified', 'disqualified', 'converted'];

    protected $fillable = ['source', 'source_detail', 'external_id', 'status', 'name', 'company', 'job_title', 'email', 'phone', 'document_type', 'document_number', 'estimated_value', 'notes', 'owner_id', 'disqualified_reason', 'account_id', 'contact_id', 'opportunity_id', 'converted_at'];

    protected function casts(): array
    {
        return ['estimated_value' => 'decimal:2', 'converted_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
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
}
