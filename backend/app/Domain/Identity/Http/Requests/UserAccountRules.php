<?php

namespace App\Domain\Identity\Http\Requests;

use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Rules to change the name, email and password of an existing account. */
final class UserAccountRules
{
    /**
     * @return array<string, mixed>
     */
    public static function rules(int $userId): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($userId)],
            'password' => ['sometimes', 'string', 'max:255', Password::defaults()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'name.*' => __('tenancy.user_name_invalid'),
            'email.unique' => __('tenancy.email_taken'),
            'password.*' => __('auth.password_rules'),
            'email.*' => __('tenancy.email_invalid'),
        ];
    }

    /**
     * Emails are stored in lower case: sign-in looks them up that way.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        if (is_string($input['email'] ?? null)) {
            $input['email'] = Str::lower(trim($input['email']));
        }

        return $input;
    }
}
