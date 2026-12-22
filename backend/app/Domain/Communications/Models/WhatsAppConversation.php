<?php

namespace App\Domain\Communications\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One customer talking to one of the company's WhatsApp lines through Bridge.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $phone_number_id
 * @property string $contact_id
 * @property string|null $contact_name
 * @property string $status open|resolved
 * @property int|null $assigned_to
 * @property int $unread_count
 * @property Carbon|null $last_inbound_at
 * @property Carbon|null $last_message_at
 * @property string|null $last_message_preview
 * @property string|null $last_message_direction
 * @property bool $last_message_has_attachments
 * @property-read User|null $assignee
 */
class WhatsAppConversation extends Model
{
    use BelongsToTenant;

    /** WhatsApp lets a business write freely for this long after the customer's last message. */
    public const WINDOW_HOURS = 24;

    protected $table = 'whatsapp_conversations';

    protected $fillable = ['phone_number_id', 'contact_id', 'contact_name', 'status', 'assigned_to', 'unread_count', 'last_inbound_at', 'last_message_at', 'last_message_preview', 'last_message_direction', 'last_message_has_attachments'];

    protected $attributes = ['status' => 'open', 'unread_count' => 0, 'last_message_has_attachments' => false];

    protected function casts(): array
    {
        return ['unread_count' => 'integer', 'last_inbound_at' => 'datetime', 'last_message_at' => 'datetime', 'last_message_has_attachments' => 'boolean'];
    }

    /** @return HasMany<WhatsAppMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(WhatsAppMessage::class, 'conversation_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function canReply(): bool
    {
        return $this->last_inbound_at !== null && $this->last_inbound_at->gt(now()->subHours(self::WINDOW_HOURS));
    }

    /** The number as people read it, or null when WhatsApp does not share it. */
    public function phone(): ?string
    {
        return ctype_digit($this->contact_id) ? '+'.$this->contact_id : null;
    }

    /** Shows this message in the list, unless a newer one is already there. */
    public function showLast(WhatsAppMessage $message): void
    {
        if ($this->last_message_at !== null && $this->last_message_at->gt($message->occurred_at)) {
            return;
        }
        $this->last_message_at = $message->occurred_at;
        $this->last_message_preview = mb_substr((string) $message->body, 0, 160);
        $this->last_message_direction = $message->direction;
        $this->last_message_has_attachments = $message->hasFile();
    }
}
