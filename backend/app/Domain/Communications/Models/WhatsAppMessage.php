<?php

namespace App\Domain\Communications\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A message of a conversation that goes through Bridge.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $conversation_id
 * @property int|null $sent_by
 * @property string $direction incoming|outgoing
 * @property string $type WhatsApp's type: text, image, audio, document…
 * @property string|null $body
 * @property array<string, scalar>|null $media
 * @property string|null $provider_message_id
 * @property string|null $bridge_message_id
 * @property string|null $status queued|sent|delivered|read|failed, only for outgoing messages
 * @property string|null $error
 * @property Carbon $occurred_at
 * @property-read User|null $sender
 */
class WhatsAppMessage extends Model
{
    use BelongsToTenant;

    public const FILE_TYPES = ['image', 'sticker', 'audio', 'video', 'document'];

    private const RANK = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    protected $table = 'whatsapp_messages';

    protected $fillable = ['conversation_id', 'sent_by', 'direction', 'type', 'body', 'media', 'provider_message_id', 'bridge_message_id', 'status', 'error', 'occurred_at'];

    protected function casts(): array
    {
        return ['media' => 'array', 'occurred_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @return BelongsTo<WhatsAppConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConversation::class, 'conversation_id');
    }

    public function hasFile(): bool
    {
        return in_array($this->type, self::FILE_TYPES, true);
    }

    /** Statuses may arrive late or twice: a message never goes back from read to delivered. */
    public function advanceTo(string $status, ?string $error = null): bool
    {
        $current = self::RANK[$this->status ?? 'queued'] ?? -1;
        if ($status === 'failed' ? $current >= self::RANK['delivered'] : (self::RANK[$status] ?? -1) <= $current) {
            return false;
        }
        $this->status = $status;
        $this->error = $status === 'failed' ? mb_substr($error ?? 'WhatsApp rechazó el mensaje.', 0, 500) : null;

        return true;
    }
}
