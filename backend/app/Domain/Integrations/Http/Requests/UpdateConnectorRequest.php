<?php

namespace App\Domain\Integrations\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\Support\SafeUrl;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateConnectorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::SETTINGS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'provider' => ['required', Rule::in(Integration::PROVIDERS)],
            'status' => ['required', Rule::in(['active', 'disabled'])],
            'endpoint' => ['nullable', 'required_if:provider,http', 'url:https', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ($problem = SafeUrl::problem($value)) !== null) {
                    $fail($problem);
                }
            }],
            'token' => ['nullable', 'string', 'max:4096'],
            // eSuite (read-only pull). The test server has no TLS, so http is accepted here.
            'base_url' => ['nullable', 'required_if:provider,esuite', 'url:http,https', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ($problem = SafeUrl::problem($value, allowHttp: true)) !== null) {
                    $fail($problem);
                }
            }],
            'api_key' => ['nullable', 'string', 'max:512'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:512'],
            'price_list_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'invoice_start_id' => ['nullable', 'integer', 'min:1'],
            'product_key' => ['required', Rule::in(['sku', 'external_id'])],
            'per_store' => ['sometimes', 'boolean'],
            'supports_reservations' => ['sometimes', 'boolean'],
            'supports_orders' => ['sometimes', 'boolean'],
            'supports_credit' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'endpoint.required_if' => 'El conector en vivo necesita la URL del servicio.',
            'base_url.required_if' => 'La conexión con eSuite necesita la URL de la API.',
        ];
    }
}
