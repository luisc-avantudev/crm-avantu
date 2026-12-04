<?php

namespace App\Domain\Accounts\Http\Requests;

use App\Domain\Identity\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A page of products from a source system (POST /api/integrations/products/sync
 * and the public API). A signed-in user needs accounts.manage; a public API
 * call has no user and was already authorized by its key's write ability.
 */
class SyncProductsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() === null || $this->user()->can(Permissions::ACCOUNTS_MANAGE);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'source' => ['required', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_.-]+$/'],
            'products' => ['required', 'array', 'min:1', 'max:1000'],
            'products.*.external_id' => ['required', 'string', 'max:160'],
            'products.*.sku' => ['sometimes', 'nullable', 'string', 'max:120'],
            'products.*.name' => ['required', 'string', 'max:255'],
            'products.*.category' => ['sometimes', 'nullable', 'string', 'max:160'],
            'products.*.brand' => ['sometimes', 'nullable', 'string', 'max:160'],
            'products.*.presentation' => ['sometimes', 'nullable', 'string', 'max:160'],
            'products.*.recurrence_type' => ['sometimes', Rule::in(['consumption', 'replenishment', 'periodic_administration', 'follow_up', 'occasional'])],
            'products.*.cycle_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'products.*.reminder_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'products.*.substitute_group' => ['sometimes', 'nullable', 'string', 'max:120'],
            'products.*.is_active' => ['sometimes', 'boolean'],
            'products.*.attributes' => ['sometimes', 'array'],
        ];
    }
}
