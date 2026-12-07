<?php

namespace App\Domain\Sales\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Laravel\Pennant\Feature;

class SalesReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        abort_unless(Feature::active('b2b'), 404);

        return $this->user()?->can(Permissions::ACCOUNTS_VIEW) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            'month' => ['sometimes', 'date_format:Y-m'],
            'pipeline_id' => ['sometimes', 'integer', Members::of('sales_pipelines')],
            'owner_id' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function from(): CarbonImmutable
    {
        return $this->localDate('from') ?? $this->today()->startOfMonth()->subMonths(2);
    }

    public function to(): CarbonImmutable
    {
        return $this->localDate('to') ?? $this->today();
    }

    public function month(): CarbonImmutable
    {
        $month = $this->string('month')->toString();

        return $month !== '' ? CarbonImmutable::createFromFormat('Y-m-d', $month.'-01', $this->timezone())?->startOfDay() ?? $this->today() : $this->today();
    }

    private function localDate(string $key): ?CarbonImmutable
    {
        $value = $this->string($key)->toString();

        return $value !== '' ? CarbonImmutable::createFromFormat('Y-m-d', $value, $this->timezone())?->startOfDay() : null;
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone())->startOfDay();
    }

    private function timezone(): string
    {
        return app(TenantContext::class)->getOrFail()->timezone;
    }
}
