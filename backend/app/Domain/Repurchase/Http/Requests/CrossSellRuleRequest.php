<?php

namespace App\Domain\Repurchase\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CrossSellRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $tenant = app(TenantContext::class)->id();
        $product = Rule::exists('products', 'id')->where('tenant_id', $tenant);
        $creating = $this->isMethod('POST');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:160'],
            'if_product_id' => ['nullable', 'integer', $product, $creating ? 'required_without:if_category' : 'sometimes'],
            'if_category' => ['nullable', 'string', 'max:160', $creating ? 'required_without:if_product_id' : 'sometimes'],
            'suggest_product_id' => ['nullable', 'integer', $product, $creating ? 'required_without:suggest_category' : 'sometimes'],
            'suggest_category' => ['nullable', 'string', 'max:160', $creating ? 'required_without:suggest_product_id' : 'sometimes'],
            'conditions' => ['sometimes', 'array:within_days,min_days_since,segment_id'],
            'conditions.within_days' => ['sometimes', 'integer', 'min:1', 'max:730'],
            'conditions.min_days_since' => ['sometimes', 'integer', 'min:0', 'max:730'],
            'conditions.segment_id' => ['sometimes', 'nullable', 'integer', Rule::exists('segments', 'id')->where('tenant_id', $tenant)],
            'priority' => ['sometimes', 'integer', 'min:-100', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
