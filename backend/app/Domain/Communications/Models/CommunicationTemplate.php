<?php

namespace App\Domain\Communications\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $key
 * @property string $name
 * @property string $channel
 * @property string|null $subject
 * @property string $body
 * @property bool $is_active
 * @property array{phone_number_id: string, template_id: string|null, template_name: string, language: string, header_text: string|null, body: string, variables: array<string, string>}|null $bridge WhatsApp only: the approved Bridge template it sends, see BridgeMessages
 */
class CommunicationTemplate extends Model
{
    use BelongsToTenant;

    protected $fillable = ['key', 'name', 'channel', 'subject', 'body', 'is_active', 'bridge'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'bridge' => 'array'];
    }
}
