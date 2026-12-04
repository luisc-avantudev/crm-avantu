<?php

namespace App\Domain\Accounts\Validation;

use App\Domain\Accounts\Models\FieldDefinition;
use Illuminate\Validation\Rule;

final class AccountCustomFieldRules
{
    /** @return array<string, list<mixed>> */
    public function rules(bool $updating = false): array
    {
        $rules = ['custom_fields' => ['sometimes', 'array']];

        foreach (FieldDefinition::query()->where('entity_type', 'account')->where('is_active', true)->get() as $field) {
            $rules['custom_fields.'.$field->key] = [
                $updating ? 'sometimes' : ($field->is_required ? 'required' : 'nullable'),
                match ($field->type) {
                    'number' => 'numeric',
                    'date' => 'date',
                    'boolean' => 'boolean',
                    'email' => 'email',
                    'select' => Rule::in($field->options),
                    default => 'string',
                },
            ];
        }

        return $rules;
    }
}
