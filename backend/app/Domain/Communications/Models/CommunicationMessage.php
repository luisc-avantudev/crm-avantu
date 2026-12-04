<?php

namespace App\Domain\Communications\Models;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\Product;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CommunicationMessage extends Model
{
    use BelongsToTenant;

    protected $fillable = ['account_id', 'contact_id', 'journey_id', 'template_id', 'product_id', 'channel', 'status', 'dedupe_key', 'anchor_order_at', 'scheduled_at', 'sent_at', 'provider_message_id', 'suppression_reason', 'error', 'metadata'];

    protected function casts(): array
    {
        return ['anchor_order_at' => 'immutable_datetime', 'scheduled_at' => 'immutable_datetime', 'sent_at' => 'immutable_datetime', 'metadata' => 'array'];
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function template()
    {
        return $this->belongsTo(CommunicationTemplate::class, 'template_id');
    }

    public function journey()
    {
        return $this->belongsTo(CommunicationJourney::class, 'journey_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
