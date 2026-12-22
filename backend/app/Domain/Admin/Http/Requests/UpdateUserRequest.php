<?php

namespace App\Domain\Admin\Http\Requests;

use App\Domain\Identity\Http\Requests\UserAccountRules;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class UpdateUserRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(UserAccountRules::normalize($this->only('email')));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->route('user');

        return UserAccountRules::rules($user instanceof User ? $user->id : 0) + [
            // The whole account: off means the person can't sign in anywhere.
            'active' => ['sometimes', 'boolean'],
            // Role and access in the companies the person already belongs to.
            'tenants' => ['sometimes', 'array', 'max:100'],
            'tenants.*.id' => ['required', 'integer', 'distinct'],
            'tenants.*.role' => ['sometimes', 'string', 'max:255'],
            'tenants.*.active' => ['sometimes', 'boolean'],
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
