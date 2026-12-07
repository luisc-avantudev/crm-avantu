<?php

namespace App\Domain\Analytics\Http\Requests;

use App\Domain\Identity\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Laravel\Pennant\Feature;

class UpdateAnalyticsSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Without the module the endpoints do not exist for the tenant.
        abort_unless(Feature::active('analytics'), 404);

        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'inactive_days' => ['required', 'integer', 'min:15', 'max:730'],
            'active_window_days' => ['required', 'integer', 'min:15', 'max:730'],
            'accuracy_tolerance_days' => ['required', 'integer', 'min:1', 'max:60'],
            'attribution_days' => ['required', 'integer', 'min:1', 'max:90'],
        ];
    }
}
