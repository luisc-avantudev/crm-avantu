<?php

namespace App\Domain\Tenancy\Http\Requests;

use App\Domain\Identity\Permissions;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::SETTINGS_MANAGE) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return RegionalRules::rules(required: false) + [
            'name' => ['sometimes', 'string', 'max:255'],
        ];
    }
}
