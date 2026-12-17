<?php

namespace App\Domain\Forms\Models;

use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A form the tenant designs to ask its customers for data the CRM lacks, sent as a
 * personal link ("enlace mágico") in campaigns and journeys. See docs/formularios.md.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $key used in the template variable {{ form.<key>.link }}
 * @property string $name
 * @property string $title
 * @property string|null $intro
 * @property string|null $thanks
 * @property list<string> $account_fields email, phone, zone or fields.<custom field key>
 * @property int|null $object_type_id
 * @property list<string> $object_fields
 * @property bool $allow_multiple
 * @property string $verification document_last4 | phone_last4 | none
 * @property int $link_days
 * @property bool $is_active
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read CustomObjectType|null $objectType
 */
class DataForm extends Model
{
    use BelongsToTenant;

    public const VERIFICATIONS = ['document_last4', 'phone_last4', 'none'];

    /** Built-in account data a form can ask for. */
    public const ACCOUNT_BASE_FIELDS = [
        'email' => ['label' => 'Correo electrónico', 'type' => 'email'],
        'phone' => ['label' => 'Teléfono', 'type' => 'text'],
        'zone' => ['label' => 'Zona o barrio', 'type' => 'text'],
    ];

    protected $fillable = ['key', 'name', 'title', 'intro', 'thanks', 'account_fields', 'object_type_id', 'object_fields', 'allow_multiple', 'verification', 'link_days', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return ['account_fields' => 'array', 'object_fields' => 'array', 'allow_multiple' => 'boolean', 'is_active' => 'boolean', 'link_days' => 'integer'];
    }

    /** @return BelongsTo<CustomObjectType, $this> */
    public function objectType(): BelongsTo
    {
        return $this->belongsTo(CustomObjectType::class, 'object_type_id');
    }

    /** @return HasMany<DataFormLink, $this> */
    public function links(): HasMany
    {
        return $this->hasMany(DataFormLink::class, 'form_id');
    }

    /** The template variable that puts each customer's link in a message. */
    public function variable(): string
    {
        return 'form.'.$this->key.'.link';
    }
}
