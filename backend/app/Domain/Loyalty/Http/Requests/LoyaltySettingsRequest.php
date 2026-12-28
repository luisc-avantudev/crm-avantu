<?php

namespace App\Domain\Loyalty\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Loyalty\Support\LoyaltySettings;
use Illuminate\Foundation\Http\FormRequest;
use Laravel\Pennant\Feature;

class LoyaltySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless(Feature::active(LoyaltySettings::MODULE), 404);

        return $this->user()?->can(Permissions::SETTINGS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'amount_per_point' => ['required', 'numeric', 'min:1', 'max:999999999'],
            'min_redeem_points' => ['required', 'integer', 'min:1', 'max:1000000'],
        ];
    }
}
