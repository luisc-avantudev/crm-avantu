<?php

namespace App\Domain\Loyalty\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Loyalty\Support\LoyaltySettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Laravel\Pennant\Feature;

class RewardRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless(Feature::active(LoyaltySettings::MODULE), 404);

        return $this->user()?->can(Permissions::SETTINGS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $context = app(TenantContext::class);

        return [
            'name' => ['required', 'string', 'max:160'],
            'points' => ['required', 'integer', 'min:'.LoyaltySettings::of($context->getOrFail())->minRedeemPoints, 'max:1000000'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'product_code' => ['nullable', 'string', 'max:100', Rule::unique('loyalty_rewards', 'product_code')->where('tenant_id', $context->id())->ignore($this->route('reward'))],
            'is_active' => ['required', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Escribe el nombre del premio.',
            'points.min' => 'Un premio cuesta al menos :min puntos, el mínimo para redimir.',
            'product_code.unique' => 'Otro premio ya usa ese código.',
        ];
    }
}
