<?php

namespace App\Domain\Communications\Http\Requests;

use App\Domain\Communications\Models\Campaign;
use App\Domain\Identity\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A campaign draft: name, channel content and audience. Email goes as plain text
 * for now; SMS is capped at 160 characters (one segment).
 */
class CampaignRequest extends FormRequest
{
    public const SMS_MAX = 160;

    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $channel = (string) $this->input('channel');

        return [
            'name' => ['required', 'string', 'max:160'],
            'channel' => ['required', Rule::in(Campaign::CHANNELS)],
            'phone_number_id' => [$channel === 'whatsapp' ? 'required' : 'prohibited', 'nullable', 'string', 'max:60', 'regex:/^[0-9]+$/'],
            'template_id' => [$channel === 'whatsapp' ? 'required' : 'prohibited', 'nullable', 'string', 'max:60', 'regex:/^[0-9]+$/'],
            'template_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'smtp_profile_id' => [$channel === 'email' ? 'required' : 'prohibited', 'nullable', 'uuid'],
            'subject' => [$channel === 'email' ? 'required' : 'prohibited', 'nullable', 'string', 'max:255'],
            'text' => [$channel === 'whatsapp' ? 'prohibited' : 'required', 'nullable', 'string', 'max:'.($channel === 'sms' ? self::SMS_MAX : 20000)],
            'audience' => ['required', 'array'],
            ...AudienceRequest::filterRules('audience.'),
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [fn (Validator $validator) => AudienceRequest::checkConditions($validator, (array) $this->input('audience.rules.conditions', []), 'audience.')];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nombre', 'channel' => 'canal', 'phone_number_id' => 'línea', 'template_id' => 'plantilla',
            'smtp_profile_id' => 'remitente', 'subject' => 'asunto', 'text' => 'texto', 'audience' => 'población',
        ];
    }

    /** @return array<string, mixed> the campaign fields */
    public function content(): array
    {
        $channel = (string) $this->validated('channel');

        return [
            'name' => $this->validated('name'),
            'channel' => $channel,
            'phone_number_id' => $channel === 'whatsapp' ? $this->validated('phone_number_id') : null,
            'template_id' => $channel === 'whatsapp' ? $this->validated('template_id') : null,
            'template_name' => $channel === 'whatsapp' ? $this->validated('template_name') : null,
            'smtp_profile_id' => $channel === 'email' ? $this->validated('smtp_profile_id') : null,
            'subject' => $channel === 'email' ? $this->validated('subject') : null,
            'text' => $channel === 'whatsapp' ? null : $this->validated('text'),
            'text_format' => $channel === 'email' ? 'plain' : null,
        ];
    }

    /** @return array<string, mixed> */
    public function audience(): array
    {
        return (array) $this->validated('audience');
    }
}
