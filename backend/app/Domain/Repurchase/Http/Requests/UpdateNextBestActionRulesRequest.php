<?php

namespace App\Domain\Repurchase\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Repurchase\Support\NextBestActionSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateNextBestActionRulesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'rules' => ['required', 'array', 'min:1', 'max:30'],
            'rules.*.key' => ['required', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_]*$/', 'distinct'],
            'rules.*.label' => ['required', 'string', 'max:160'],
            'rules.*.signal' => ['required', Rule::in(NextBestActionSettings::SIGNALS)],
            'rules.*.enabled' => ['required', 'boolean'],
            'rules.*.weight' => ['required', 'integer', 'min:0', 'max:1000'],
            'rules.*.min_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'rules.*.segment_id' => ['nullable', 'integer', Rule::exists('segments', 'id')->where('tenant_id', app(TenantContext::class)->id())],
            'rules.*.channel' => ['required', Rule::in(NextBestActionSettings::CHANNELS)],
        ];
    }
}
