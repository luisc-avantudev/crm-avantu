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
use Illuminate\Validation\Validator;

class StoreTenantRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(EmailDomainRules::normalize(['slug' => strtolower((string) $this->input('slug'))] + $this->only('allowed_email_domains')));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return RegionalRules::rules(required: false) + EmailDomainRules::rules() + [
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

    /**
     * The owner must already have an email the company allows.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $domains = $this->input('allowed_email_domains');
            if ($validator->errors()->isNotEmpty() || ! is_array($domains)) {
                return;
            }

            $tenant = new Tenant(['allowed_email_domains' => $domains]);
            if (! $tenant->allowsEmail((string) $this->input('owner_email'))) {
                $validator->errors()->add('owner_email', __('tenancy.email_domain_not_allowed', ['domains' => $tenant->allowedEmailDomainsLabel()]));
            }
        }];
    }
}
