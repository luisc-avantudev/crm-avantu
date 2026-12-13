<?php

namespace App\Domain\Repurchase\Http\Requests;

use App\Domain\Identity\Permissions;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRepurchaseSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'stock_check' => ['required', 'boolean'],
            'out_of_stock_action' => ['required', Rule::in(RepurchaseSettings::OUT_OF_STOCK_ACTIONS)],
            'postpone_days' => ['required', 'integer', 'min:1', 'max:30'],
            'max_postpone_days' => ['required', 'integer', 'min:1', 'max:60', 'gte:postpone_days'],
            'low_stock_threshold' => ['required', 'numeric', 'min:0', 'max:100000'],
            'demand_horizon_days' => ['required', 'integer', 'min:1', 'max:90'],
            'cart_url' => ['nullable', 'string', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! str_contains($value, '{items}')) {
                    $fail('La URL del carrito debe incluir {items}, donde van los productos.');
                } elseif (! self::webUrl(str_replace('{items}', 'items', $value))) {
                    $fail('La URL del carrito debe empezar por https:// o http://.');
                }
            }],
            'item_format' => ['required', 'string', 'max:120', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! str_contains($value, '{key}')) {
                    $fail('El formato debe incluir {key}, el código del producto.');
                }
            }],
            'item_separator' => ['required', 'string', 'max:5'],
            'store_url' => ['nullable', 'string', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! self::webUrl($value)) {
                    $fail('La página de la tienda debe empezar por https:// o http://.');
                }
            }],
            'link_days' => ['required', 'integer', 'min:1', 'max:365'],
            'price_list_key' => ['nullable', 'string', 'max:80'],
            'delivery_conditions' => ['nullable', 'string', 'max:500'],
            'delivery_by_zone' => ['sometimes', 'array', 'max:200'],
            'delivery_by_zone.*' => ['nullable', 'string', 'max:500'],
            'alert_emails' => ['sometimes', 'array', 'max:'.RepurchaseSettings::MAX_ALERT_EMAILS],
            'alert_emails.*' => ['required', 'string', 'email', 'max:254'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'alert_emails.max' => 'Máximo '.RepurchaseSettings::MAX_ALERT_EMAILS.' correos para las alertas.',
            'alert_emails.*.email' => 'El correo :input no es válido.',
        ];
    }

    private static function webUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false && in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true);
    }
}
