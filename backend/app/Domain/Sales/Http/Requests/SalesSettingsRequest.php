<?php

namespace App\Domain\Sales\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Sales\Support\SalesSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Laravel\Pennant\Feature;

class SalesSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless(Feature::active('b2b'), 404);

        return $this->user()?->can(Permissions::SETTINGS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'repurchase_opportunities' => ['required', 'boolean'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:90'],
            'max_days_overdue' => ['required', 'integer', 'min:1', 'max:730'],
            'close_in_days' => ['required', 'integer', 'min:1', 'max:180'],
            'quote_prefix' => ['required', 'string', 'max:12', 'regex:/^[A-Za-z0-9\-_\/]+$/'],
            'quote_validity_days' => ['required', 'integer', 'min:1', 'max:365'],
            'default_tax_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'quote_terms' => ['nullable', 'string', 'max:10000'],
            'order_destination' => ['required', Rule::in(SalesSettings::DESTINATIONS)],
            'lead_form_enabled' => ['required', 'boolean'],
        ];
    }
}
