<?php

namespace App\Domain\Integrations\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Support\SafeUrl;
use App\Domain\Integrations\Webhooks\WebhookPublisher;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WebhookEndpointRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::SETTINGS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'url' => [$required, 'url:https', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ($problem = SafeUrl::problem($value)) !== null) {
                    $fail($problem);
                }
            }],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'events' => [$required, 'array', 'min:1'],
            'events.*' => ['string', Rule::in(['*', ...array_keys(WebhookPublisher::EVENTS)])],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
