<?php

namespace App\Domain\Communications\Http\Requests;

use App\Domain\Communications\Bridge\WhatsAppTemplate;
use App\Domain\Identity\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A WhatsApp template as the CRM form sends it. Name and language can only be
 * set when creating (Meta keeps them). Limits follow Meta's template rules.
 */
class BridgeTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'phone_number_id' => ['required', 'string', 'regex:/^[0-9]{1,40}$/'],
            'name' => [$creating ? 'required' : 'prohibited', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'],
            'language' => [$creating ? 'required' : 'prohibited', 'string', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'category' => ['required', Rule::in(WhatsAppTemplate::CATEGORIES)],
            'header' => ['sometimes', 'array:format,text,handle'],
            'header.format' => ['required_with:header', Rule::in(WhatsAppTemplate::HEADER_FORMATS)],
            'header.text' => ['nullable', 'required_if:header.format,TEXT', 'string', 'max:60'],
            'header.handle' => ['nullable', 'required_if:header.format,IMAGE,VIDEO,DOCUMENT', 'string', 'max:2048'],
            'body' => ['required', 'string', 'max:1024'],
            'footer' => ['nullable', 'string', 'max:60'],
            'buttons' => ['sometimes', 'array', 'max:10'],
            'buttons.*' => ['array:type,text,value'],
            'buttons.*.type' => ['required', Rule::in(WhatsAppTemplate::BUTTON_TYPES)],
            'buttons.*.text' => ['required', 'string', 'max:25'],
            'buttons.*.value' => ['nullable', 'required_unless:buttons.*.type,QUICK_REPLY', 'string', 'max:2000'],
            'examples' => ['sometimes', 'array'],
            'examples.*' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $header = (string) $this->input('header.text', '');
            if (count(WhatsAppTemplate::variables($header)) > 1) {
                $validator->errors()->add('header.text', 'El encabezado admite una sola variable.');
            }
            $examples = (array) $this->input('examples', []);
            foreach (WhatsAppTemplate::variables($header.' '.$this->input('body')) as $name) {
                if (blank($examples[$name] ?? null)) {
                    $validator->errors()->add("examples.{$name}", "Escribe un ejemplo para {{{$name}}}: Meta lo pide para revisar la plantilla.");
                }
            }
            if (preg_match('/\{\{\s*\d+\s*\}\}/', $header.' '.$this->input('body')) === 1) {
                $validator->errors()->add('body', 'Usa variables con nombre, como {{nombre}}, no números.');
            }
            foreach ((array) $this->input('buttons', []) as $index => $button) {
                $value = (string) ($button['value'] ?? '');
                if (($button['type'] ?? '') === 'URL' && ! str_starts_with($value, 'https://')) {
                    $validator->errors()->add("buttons.{$index}.value", 'El enlace debe empezar por https://.');
                }
                if (($button['type'] ?? '') === 'PHONE_NUMBER' && preg_match('/^\+[1-9][0-9]{7,14}$/', $value) !== 1) {
                    $validator->errors()->add("buttons.{$index}.value", 'Escribe el teléfono con indicativo, por ejemplo +573001234567.');
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'phone_number_id' => 'línea', 'name' => 'nombre', 'language' => 'idioma', 'category' => 'categoría',
            'header.text' => 'texto del encabezado', 'header.handle' => 'archivo de muestra', 'body' => 'cuerpo',
            'footer' => 'pie', 'buttons.*.text' => 'texto del botón', 'buttons.*.value' => 'enlace o teléfono del botón',
        ];
    }

    /** @return array<string, mixed> the `template` object Bridge expects */
    public function template(): array
    {
        $data = $this->validated();
        $template = [
            'category' => $data['category'],
            'parameter_format' => 'NAMED',
            'components' => WhatsAppTemplate::components($data),
        ];
        if ($this->isMethod('POST')) {
            $template = ['name' => $data['name'], 'language' => $data['language'], ...$template];
        }

        return $template;
    }
}
