<?php

namespace App\Domain\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConvertLeadRequest extends FormRequest
{
    use ManagesSales;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'account_id' => ['nullable', 'integer', Members::of('accounts')],
            'create_opportunity' => ['sometimes', 'boolean'],
            'opportunity_name' => ['nullable', 'string', 'max:200'],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'expected_close_date' => ['nullable', 'date'],
            'pipeline_id' => ['nullable', 'integer', Members::of('sales_pipelines')],
            'owner_id' => ['nullable', 'integer', Members::user()],
        ];
    }
}
