<?php

namespace App\Domain\Admin\Http\Requests;

use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Http\Requests\RegionalRules;
use App\Domain\Tenancy\Plans;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTenantRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $plans = app(Plans::class);

        return RegionalRules::rules(required: false) + [
            'name' => ['sometimes', 'string', 'max:255'],
            'plan' => ['sometimes', 'string', Rule::in($plans->names())],
            'status' => ['sometimes', Rule::enum(TenantStatus::class)],
            // Per-tenant overrides of the plan. null removes the override.
            'limits' => ['sometimes', 'nullable', 'array:users,api_requests_per_minute'],
            'limits.*' => ['nullable', 'integer', 'min:0'],
            'features' => ['sometimes', 'nullable', 'array:'.implode(',', $plans->modules())],
            'features.*' => ['nullable', 'boolean'],
        ];
    }
}
