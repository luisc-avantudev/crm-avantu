<?php

namespace App\Domain\Repurchase\Http\Requests;

use App\Domain\Repurchase\Models\RepurchaseLink;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRepurchaseLinkRequest extends FormRequest
{
    /** Authorization happens in the route: a user permission or an API key ability. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $tenant = app(TenantContext::class)->id();

        return [
            'mode' => ['required', Rule::in(RepurchaseLink::MODES)],
            'product_id' => ['nullable', 'required_if:mode,habitual', 'integer', Rule::exists('products', 'id')->where('tenant_id', $tenant)],
            'contact_id' => ['sometimes', 'nullable', 'integer', Rule::exists('contacts', 'id')->where('tenant_id', $tenant)],
        ];
    }
}
