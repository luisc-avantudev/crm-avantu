<?php

namespace App\Domain\Communications\Http\Requests;

use App\Domain\Identity\Permissions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A Mailrelay account in Bridge. The account domain is set only on create; on
 * update an omitted or empty api_key keeps the one Bridge already has.
 */
class BridgeEmailProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }

    /** People paste the whole address of their account: only the domain is kept. */
    protected function prepareForValidation(): void
    {
        $host = $this->input('account_host');
        if (is_string($host)) {
            $host = preg_replace('#^https?://#', '', mb_strtolower(trim($host))) ?? '';
            $this->merge(['account_host' => explode('/', $host)[0]]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $required = $creating ? 'required' : 'sometimes';

        return [
            'account_host' => [$creating ? 'required' : 'prohibited', 'string', 'max:255', 'regex:/^[a-z0-9][a-z0-9-]*\.ipzmarketing\.com$/'],
            'name' => [$required, 'string', 'max:160'],
            'api_key' => [$creating ? 'required' : 'nullable', 'string', 'max:512'],
            'from_email' => [$required, 'email', 'max:255'],
            'from_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'marketing_enabled' => ['sometimes', 'boolean'],
            'transactional_enabled' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'account_host.regex' => 'Escribe el dominio de tu cuenta de Mailrelay, por ejemplo empresa.ipzmarketing.com.',
            'account_host.prohibited' => 'El dominio de la cuenta no se puede cambiar. Crea otra cuenta si es distinta.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'account_host' => 'dominio de la cuenta', 'name' => 'nombre', 'api_key' => 'API key',
            'from_email' => 'correo remitente', 'from_name' => 'nombre del remitente',
        ];
    }

    /** @return array<string, mixed> only what Bridge accepts; a blank key is left out */
    public function payload(): array
    {
        $data = $this->validated();
        if (blank($data['api_key'] ?? null)) {
            unset($data['api_key']);
        }

        return $data;
    }
}
