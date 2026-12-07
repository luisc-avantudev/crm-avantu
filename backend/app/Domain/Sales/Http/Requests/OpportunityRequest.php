<?php

namespace App\Domain\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OpportunityRequest extends FormRequest
{
    use ManagesSales;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:200'],
            'account_id' => [$creating ? 'required' : 'sometimes', 'integer', Members::of('accounts')],
            'contact_id' => ['sometimes', 'nullable', 'integer', Members::of('contacts')],
            'pipeline_id' => ['sometimes', 'nullable', 'integer', Members::of('sales_pipelines')],
            'stage_id' => ['sometimes', 'nullable', 'integer', Members::of('sales_stages')],
            'owner_id' => ['sometimes', 'nullable', 'integer', Members::user()],
            'amount' => ['sometimes', 'numeric', 'min:0', 'max:999999999999'],
            'expected_close_date' => ['sometimes', 'nullable', 'date'],
            'lost_reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
