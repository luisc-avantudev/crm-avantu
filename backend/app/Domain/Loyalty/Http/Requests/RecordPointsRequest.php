<?php

namespace App\Domain\Loyalty\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Loyalty\Models\LoyaltyMovement;
use App\Domain\Loyalty\Support\LoyaltySettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Laravel\Pennant\Feature;

class RecordPointsRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless(Feature::active(LoyaltySettings::MODULE), 404);

        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('invoice_number'))) {
            $this->merge(['invoice_number' => LoyaltyMovement::normalizeInvoice($this->input('invoice_number'))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $tenant = app(TenantContext::class)->id();
        $type = $this->input('type');

        return [
            'type' => ['required', Rule::in(LoyaltyMovement::TYPES)],
            // Only an adjustment can be negative. A reward sets its own points.
            'points' => [Rule::requiredIf(! $this->filled('reward_id')), 'nullable', 'integer', $type === LoyaltyMovement::ADJUST ? 'min:-1000000' : 'min:1', 'max:1000000', 'not_in:0'],
            'reward_id' => ['nullable', 'integer', Rule::prohibitedIf($type !== LoyaltyMovement::REDEEM), Rule::exists('loyalty_rewards', 'id')->where('tenant_id', $tenant)->where('is_active', true)],
            'purchase_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999', Rule::prohibitedIf($type !== LoyaltyMovement::EARN)],
            'invoice_number' => ['nullable', 'string', 'max:100', ...($type === LoyaltyMovement::EARN
                ? [Rule::unique('loyalty_movements', 'invoice_number')->where('tenant_id', $tenant)->where('type', LoyaltyMovement::EARN)] : [])],
            'note' => [Rule::requiredIf($type === LoyaltyMovement::ADJUST), 'nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'points.required' => 'Escribe cuántos puntos.',
            'points.integer' => 'Los puntos son números enteros.',
            'points.min' => 'Escribe al menos 1 punto.',
            'points.max' => 'Son demasiados puntos para un solo movimiento.',
            'points.not_in' => 'Escribe una cantidad distinta de cero.',
            'reward_id.exists' => 'Ese premio ya no está activo.',
            'invoice_number.unique' => 'Los puntos de esa factura ya se acumularon.',
            'note.required' => 'Explica por qué corriges el saldo.',
        ];
    }
}
