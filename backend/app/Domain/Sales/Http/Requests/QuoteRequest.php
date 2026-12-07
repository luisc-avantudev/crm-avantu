<?php

namespace App\Domain\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class QuoteRequest extends FormRequest
{
    use ManagesSales;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'account_id' => [$creating ? 'required_without:opportunity_id' : 'sometimes', 'nullable', 'integer', Members::of('accounts')],
            'opportunity_id' => ['sometimes', 'nullable', 'integer', Members::of('opportunities')],
            'contact_id' => ['sometimes', 'nullable', 'integer', Members::of('contacts')],
            'price_list_id' => ['sometimes', 'nullable', 'integer', Members::of('price_lists')],
            'valid_until' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'terms' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'items' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['nullable', 'integer', Members::of('products'), 'required_without:items.*.description'],
            'items.*.description' => ['nullable', 'string', 'max:255'],
            'items.*.sku' => ['nullable', 'string', 'max:120'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'required_without:items.*.product_id'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'items.required' => 'Agrega al menos un producto.',
            'items.*.product_id.required_without' => 'Elige un producto o escribe una descripción.',
            'items.*.unit_price.required_without' => 'Escribe el precio de la línea.',
        ];
    }
}
