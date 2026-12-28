<?php

namespace App\Domain\Communications\Http\Requests;

use App\Domain\Communications\Audience\AudienceValues;
use App\Domain\Communications\Campaigns\EmailHtml;
use App\Domain\Communications\Models\Campaign;
use App\Domain\Forms\Models\DataForm;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A campaign draft: name, channel content and audience. Email goes as plain text
 * or as HTML from the visual editor (with an optional plain-text alternative);
 * SMS is capped at 160 characters (one segment).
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
        $html = $channel === 'email' && $this->input('text_format') === 'html';
        $mailrelay = $this->viaMailrelay();

        return [
            'name' => ['required', 'string', 'max:160'],
            'channel' => ['required', Rule::in(Campaign::CHANNELS)],
            'phone_number_id' => [$channel === 'whatsapp' ? 'required' : 'prohibited', 'nullable', 'string', 'max:60', 'regex:/^[0-9]+$/'],
            'template_id' => [$channel === 'whatsapp' ? 'required' : 'prohibited', 'nullable', 'string', 'max:60', 'regex:/^[0-9]+$/'],
            'template_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            // An email goes by SMTP (its sender) or by Mailrelay (the account and one of its groups), never both.
            'smtp_profile_id' => [$channel === 'email' && ! $mailrelay ? 'required' : 'prohibited', 'nullable', 'uuid'],
            'email_provider_profile_id' => [$channel === 'email' ? 'sometimes' : 'prohibited', 'nullable', 'uuid'],
            'email_audience_id' => [$mailrelay ? 'required' : 'prohibited', 'nullable', 'integer', 'min:1'],
            'email_audience_name' => [$mailrelay ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:255'],
            'subject' => [$channel === 'email' ? 'required' : 'prohibited', 'nullable', 'string', 'max:255'],
            'text_format' => [$channel === 'email' ? 'sometimes' : 'prohibited', 'nullable', Rule::in(['plain', 'html'])],
            'text' => [$channel === 'whatsapp' ? 'prohibited' : ($html ? 'nullable' : 'required'), 'nullable', 'string', 'max:'.($channel === 'sms' ? self::SMS_MAX : 30000)],
            'html' => [$html ? 'required' : 'prohibited', 'nullable', 'string', 'max:'.EmailHtml::MAX_LENGTH],
            // Data form whose personal link goes in the {{enlace}} column of each recipient.
            'form_id' => [$mailrelay ? 'prohibited' : 'sometimes', 'nullable', 'integer', Rule::exists('data_forms', 'id')->where('tenant_id', app(TenantContext::class)->id())->where('is_active', true)],
            // CRM template the email or SMS text was copied from (its channel must match).
            'message_template_id' => [$channel === 'whatsapp' ? 'prohibited' : 'sometimes', 'nullable', 'integer',
                Rule::exists('communication_templates', 'id')->where('tenant_id', app(TenantContext::class)->id())->where('channel', $channel)],
            'audience' => ['required', 'array'],
            ...AudienceRequest::filterRules('audience.'),
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [
            fn (Validator $validator) => AudienceRequest::checkConditions($validator, (array) $this->input('audience.rules.conditions', []), 'audience.'),
            function (Validator $validator): void {
                $texts = implode("\n", array_map(fn ($value) => is_string($value) ? $value : '', [$this->input('subject'), $this->input('text'), $this->input('html')]));
                if ($this->viaMailrelay()) {
                    $unknown = AudienceValues::unknownInMailrelay($texts);
                    if ($unknown !== []) {
                        $validator->errors()->add($this->input('text_format') === 'html' ? 'html' : 'text',
                            'Mailrelay solo admite las variables nombre y correo. Quita '.implode(', ', $unknown).' o envía la campaña por SMTP.');
                    }

                    return;
                }
                if ($this->input('form_id') === null && preg_match('/{{\s*enlace\s*}}/', $texts) === 1) {
                    $validator->errors()->add('form_id', 'El mensaje usa {{enlace}}: elige el formulario al que lleva el enlace.');

                    return;
                }
                // Short names ({{nombre}}) and catalog names ({{contact.first_name}}) both work.
                $unknown = array_diff(AudienceValues::unknown($texts, $this->formKey()), [AudienceValues::LINK_COLUMN]);
                if ($unknown !== []) {
                    $field = $this->input('text_format') === 'html' ? 'html' : 'text';
                    $validator->errors()->add($field, 'Variables no disponibles en campañas: '.implode(', ', $unknown).'.');
                }
            },
            function (Validator $validator): void {
                $html = $this->input('html');
                if (is_string($html) && ! $validator->errors()->has('html')) {
                    foreach (EmailHtml::problems($html) as $problem) {
                        $validator->errors()->add('html', $problem);
                    }
                }
            },
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['form_id.prohibited' => 'Mailrelay no admite enlaces personales: quita el formulario o envía la campaña por SMTP.'];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nombre', 'channel' => 'canal', 'phone_number_id' => 'línea', 'template_id' => 'plantilla',
            'smtp_profile_id' => 'remitente', 'email_provider_profile_id' => 'cuenta de Mailrelay', 'email_audience_id' => 'grupo de Mailrelay', 'subject' => 'asunto', 'text' => 'texto', 'html' => 'diseño del correo', 'audience' => 'población', 'form_id' => 'formulario', 'message_template_id' => 'plantilla',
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
            'email_provider_profile_id' => $this->viaMailrelay() ? $this->validated('email_provider_profile_id') : null,
            'email_audience_id' => $this->viaMailrelay() ? (int) $this->validated('email_audience_id') : null,
            'email_audience_name' => $this->viaMailrelay() ? $this->validated('email_audience_name') : null,
            'subject' => $channel === 'email' ? AudienceValues::toColumns($this->validated('subject'), $this->formKey()) : null,
            'text' => $channel === 'whatsapp' ? null : AudienceValues::toColumns($this->validated('text') ?: null, $this->formKey()),
            'text_format' => $channel === 'email' ? ($this->validated('text_format') ?? 'plain') : null,
            'html' => $channel === 'email' && $this->validated('text_format') === 'html' ? AudienceValues::toColumns($this->validated('html'), $this->formKey()) : null,
            'form_id' => $this->validated('form_id'),
            'message_template_id' => $channel === 'whatsapp' ? null : $this->validated('message_template_id'),
        ];
    }

    /** The email goes through the company's Mailrelay account instead of an SMTP sender. */
    private function viaMailrelay(): bool
    {
        return $this->input('channel') === 'email' && $this->filled('email_provider_profile_id');
    }

    /** Key of the campaign's data form, whose link variable is the {{enlace}} column. */
    private function formKey(): ?string
    {
        $id = $this->input('form_id');

        return is_numeric($id) ? DataForm::query()->whereKey((int) $id)->value('key') : null;
    }

    /** @return array<string, mixed> */
    public function audience(): array
    {
        return (array) $this->validated('audience');
    }
}
