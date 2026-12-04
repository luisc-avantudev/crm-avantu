<?php

namespace App\Domain\Integrations\Http\Requests;

use App\Domain\Identity\Permissions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A page of stock levels from a source system. A signed-in user needs
 * accounts.manage; a public API call was already authorized by its key.
 */
class SyncInventoryRequest extends FormRequest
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
            'items' => ['required', 'array', 'min:1', 'max:2000'],
            'items.*.external_id' => ['nullable', 'required_without:items.*.sku', 'string', 'max:160'],
            'items.*.sku' => ['nullable', 'required_without:items.*.external_id', 'string', 'max:120'],
            'items.*.store' => ['sometimes', 'nullable', 'string', 'max:120'],
            'items.*.quantity' => ['required', 'numeric', 'min:-1000000', 'max:100000000'],
            'items.*.reserved' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000000'],
        ];
    }
}
