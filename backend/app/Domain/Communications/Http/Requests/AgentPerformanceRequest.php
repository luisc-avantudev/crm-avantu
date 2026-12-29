<?php

namespace App\Domain\Communications\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Period of the agents' report, in days of the company's time zone. */
class AgentPerformanceRequest extends FormRequest
{
    private const MAX_DAYS = 366;

    /** Supervision of other people's work: the same permission as the audit log. */
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::AUDIT_VIEW) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && $this->from()->diffInDays($this->until()) > self::MAX_DAYS) {
                $validator->errors()->add('to', 'El periodo no puede pasar de un año.');
            }
        }];
    }

    public function from(): CarbonImmutable
    {
        return $this->day('from');
    }

    /** The day after the last one, exclusive. */
    public function until(): CarbonImmutable
    {
        return $this->day('to')->addDay();
    }

    private function day(string $key): CarbonImmutable
    {
        return CarbonImmutable::parse($this->string($key)->toString(), app(TenantContext::class)->getOrFail()->timezone)->startOfDay();
    }
}
