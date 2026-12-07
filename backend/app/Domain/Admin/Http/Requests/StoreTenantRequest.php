<?php

namespace App\Domain\Admin\Http\Requests;

use App\Domain\Billing\Models\Subscription;
use App\Domain\IndustryPacks\IndustryPacks;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Http\Requests\RegionalRules;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Plans;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreTenantRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['slug' => strtolower((string) $this->input('slug'))]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return RegionalRules::rules(required: false) + [
            'slug' => ['required', 'string', 'max:63', 'regex:'.Tenant::SLUG_PATTERN, Rule::notIn(Tenant::RESERVED_SLUGS), Rule::unique('tenants', 'slug')],
            'name' => ['required', 'string', 'max:255'],
            'plan' => ['required', 'string', Rule::in(app(Plans::class)->names())],
            'status' => ['sometimes', Rule::enum(TenantStatus::class)],
            // Industry pack applied right after creating the tenant (backend/packs).
            'industry_pack' => ['nullable', 'string', Rule::in(app(IndustryPacks::class)->keys())],
            'billing_cycle' => ['sometimes', Rule::in(Subscription::CYCLES)],
            'owner_email' => ['required', 'email', 'max:255'],
            // Only needed when the owner has no account yet.
            'owner_name' => ['nullable', 'string', 'max:255'],
            'owner_password' => ['nullable', Password::defaults()],
        ];
    }
}
