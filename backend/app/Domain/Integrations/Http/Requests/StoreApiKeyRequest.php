<?php

namespace App\Domain\Integrations\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Models\ApiKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreApiKeyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::SETTINGS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(ApiKey::ABILITIES)],
            'expires_at' => ['nullable', 'date', 'after:today'],
        ];
    }
}
