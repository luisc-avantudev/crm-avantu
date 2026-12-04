<?php

namespace App\Domain\Accounts\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A page of orders from a source system (POST /api/integrations/orders/sync and
 * the public API). A signed-in user needs accounts.manage; a public API call
 * has no user and was already authorized by its key's write ability.
 */
class SyncOrdersRequest extends FormRequest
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
            'orders' => ['required', 'array', 'min:1', 'max:500'],
            'orders.*.external_id' => ['required', 'string', 'max:160'],
            'orders.*.channel' => ['nullable', 'string', 'max:80'],
            'orders.*.store' => ['nullable', 'string', 'max:120'],
            'orders.*.status' => ['sometimes', Rule::in(['completed', 'cancelled', 'refunded', 'pending'])],
            'orders.*.currency' => ['sometimes', 'string', 'size:3', 'alpha'],
            'orders.*.occurred_at' => ['required', 'date'],
            'orders.*.subtotal' => ['sometimes', 'numeric', 'min:0'],
            'orders.*.discount_total' => ['sometimes', 'numeric', 'min:0'],
            'orders.*.total' => ['sometimes', 'numeric', 'min:0'],
            'orders.*.margin' => ['sometimes', 'nullable', 'numeric'],
            'orders.*.promotion' => ['sometimes', 'nullable', 'array'],
            'orders.*.source_payload' => ['sometimes', 'array'],
            'orders.*.customer' => ['sometimes', 'array'],
            'orders.*.customer.name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'orders.*.customer.type' => ['sometimes', Rule::in(['person', 'organization'])],
            'orders.*.customer.document_type' => ['sometimes', 'nullable', 'string', 'max:30'],
            'orders.*.customer.document_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'orders.*.customer.email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'orders.*.customer.phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'orders.*.items' => ['required', 'array', 'min:1', 'max:500'],
            'orders.*.items.*.external_id' => ['sometimes', 'nullable', 'string', 'max:160'],
            'orders.*.items.*.product_external_id' => ['sometimes', 'nullable', 'string', 'max:160'],
            'orders.*.items.*.sku' => ['sometimes', 'nullable', 'string', 'max:120'],
            'orders.*.items.*.product_name' => ['sometimes', 'required_without:orders.*.items.*.sku', 'string', 'max:255'],
            'orders.*.items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'orders.*.items.*.list_price' => ['sometimes', 'numeric', 'min:0'],
            'orders.*.items.*.unit_price' => ['sometimes', 'numeric', 'min:0'],
            'orders.*.items.*.discount' => ['sometimes', 'numeric', 'min:0'],
            'orders.*.items.*.total' => ['sometimes', 'numeric', 'min:0'],
            'orders.*.items.*.promotion' => ['sometimes', 'nullable', 'array'],
            'orders.*.items.*.pet_record_id' => ['sometimes', 'nullable', 'integer', Rule::exists('custom_records', 'id')->where('tenant_id', app(TenantContext::class)->id())],
            'orders.*.items.*.category' => ['sometimes', 'nullable', 'string', 'max:160'],
            'orders.*.items.*.brand' => ['sometimes', 'nullable', 'string', 'max:160'],
            'orders.*.items.*.presentation' => ['sometimes', 'nullable', 'string', 'max:160'],
            'orders.*.items.*.recurrence_type' => ['sometimes', 'string', Rule::in(['consumption', 'replenishment', 'periodic_administration', 'follow_up', 'occasional'])],
            'orders.*.items.*.cycle_days' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'orders.*.items.*.reminder_days' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'orders.*.items.*.substitute_group' => ['sometimes', 'nullable', 'string', 'max:120'],
            'orders.*.items.*.attributes' => ['sometimes', 'array'],
        ];
    }
}
