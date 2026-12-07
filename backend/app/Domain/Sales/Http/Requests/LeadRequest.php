<?php

namespace App\Domain\Sales\Http\Requests;

use App\Domain\Sales\Models\Lead;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LeadRequest extends FormRequest
{
    use ManagesSales;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');

        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:160'],
            'company' => ['sometimes', 'nullable', 'string', 'max:160'],
            'job_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'email' => ['sometimes', 'nullable', 'email', 'max:254'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'document_type' => ['sometimes', 'nullable', 'string', 'max:30'],
            'document_number' => ['sometimes', 'nullable', 'string', 'max:80'],
            'estimated_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'owner_id' => ['sometimes', 'nullable', 'integer', Members::user()],
            'source_detail' => ['sometimes', 'nullable', 'string', 'max:160'],
            'status' => ['sometimes', Rule::in(array_diff(Lead::STATUSES, ['converted']))],
            'disqualified_reason' => ['nullable', 'string', 'max:255', 'required_if:status,disqualified'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['disqualified_reason.required_if' => 'Indica por qué se descarta el lead.'];
    }
}
