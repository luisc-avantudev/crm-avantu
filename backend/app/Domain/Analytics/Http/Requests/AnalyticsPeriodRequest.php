<?php

namespace App\Domain\Analytics\Http\Requests;

use App\Domain\Identity\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Laravel\Pennant\Feature;

/** A range of calendar months (YYYY-MM). Defaults to the last 12 months, current one included. */
class AnalyticsPeriodRequest extends FormRequest
{
    public const MAX_MONTHS = 24;

    public function authorize(): bool
    {
        // Without the module the endpoints do not exist for the tenant.
        abort_unless(Feature::active('analytics'), 404);

        return $this->user()?->can(Permissions::ACCOUNTS_VIEW) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'date_format:Y-m'],
            'to' => ['sometimes', 'date_format:Y-m'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if ($this->from() > $this->to()) {
                $validator->errors()->add('from', 'El mes inicial debe ser anterior o igual al final.');
            } elseif ($this->from()->diffInMonths($this->to()) >= self::MAX_MONTHS) {
                $validator->errors()->add('from', 'El periodo puede abarcar hasta '.self::MAX_MONTHS.' meses.');
            }
        }];
    }

    public function from(): CarbonImmutable
    {
        return $this->filled('from') ? CarbonImmutable::parse($this->input('from').'-01')->startOfDay() : $this->to()->subMonths(11);
    }

    public function to(): CarbonImmutable
    {
        return $this->filled('to') ? CarbonImmutable::parse($this->input('to').'-01')->startOfDay() : CarbonImmutable::now()->startOfMonth()->startOfDay();
    }
}
