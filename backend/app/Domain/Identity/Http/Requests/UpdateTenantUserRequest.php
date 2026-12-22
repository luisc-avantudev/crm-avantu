<?php

namespace App\Domain\Identity\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTenantUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::USERS_MANAGE) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(UserAccountRules::normalize($this->only('email')));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return UserAccountRules::rules((int) $this->route('user')) + [
            'role' => ['sometimes', 'string', Rule::exists('roles', 'name')->where('tenant_id', app(TenantContext::class)->id())],
            // Access to this company; the account stays.
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return UserAccountRules::messages();
    }
}
