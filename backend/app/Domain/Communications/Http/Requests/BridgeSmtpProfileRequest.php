<?php

namespace App\Domain\Communications\Http\Requests;

use App\Domain\Identity\Permissions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A Bridge SMTP profile. On create every field is required; on update an
 * omitted or empty password keeps the one Bridge already has.
 */
class BridgeSmtpProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:120'],
            'host' => [$required, 'string', 'max:255', 'regex:/^[A-Za-z0-9.-]+$/'],
            'port' => [$required, 'integer', 'in:465,587'],
            'username' => [$required, 'string', 'max:255'],
            'password' => [$this->isMethod('POST') ? 'required' : 'nullable', 'string', 'max:1024'],
            'from_email' => [$required, 'email', 'max:255'],
            'from_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nombre', 'host' => 'servidor', 'port' => 'puerto', 'username' => 'usuario',
            'password' => 'contraseña', 'from_email' => 'correo remitente', 'from_name' => 'nombre del remitente',
        ];
    }

    /** @return array<string, mixed> only what Bridge accepts; a blank password is left out */
    public function payload(): array
    {
        $data = $this->validated();
        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }

        return $data;
    }
}
