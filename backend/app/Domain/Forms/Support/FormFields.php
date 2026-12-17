<?php

namespace App\Domain\Forms\Support;

use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Models\FieldDefinition;
use App\Domain\Forms\Models\DataForm;
use Illuminate\Validation\Rule;

/**
 * The fields a form can ask for and the rules of the customer's answers.
 *
 * Account fields are `email`, `phone`, `zone` or `fields.<custom field key>`. Object
 * fields are the keys of the custom object's fields, except calculated ones; the
 * object's required fields are always asked, so a new record is never incomplete.
 *
 * @phpstan-type Field array{key: string, label: string, type: string, options: list<string>, required: bool}
 */
final class FormFields
{
    /** @return list<Field> every account field a form can ask for */
    public static function accountCatalog(): array
    {
        $fields = [];
        foreach (DataForm::ACCOUNT_BASE_FIELDS as $key => $field) {
            $fields[] = ['key' => $key, 'label' => $field['label'], 'type' => $field['type'], 'options' => [], 'required' => false];
        }
        foreach (FieldDefinition::query()->where('entity_type', 'account')->where('is_active', true)->orderBy('position')->get() as $definition) {
            $fields[] = [
                'key' => 'fields.'.$definition->key,
                'label' => $definition->label,
                'type' => $definition->type,
                'options' => $definition->options ?? [],
                'required' => false,
            ];
        }

        return $fields;
    }

    /** @return list<Field> the object fields a form can ask for (calculated ones are worked out) */
    public static function objectCatalog(CustomObjectType $type): array
    {
        $fields = [];
        foreach ($type->fields as $field) {
            if ($field['type'] === 'calculated') {
                continue;
            }
            $fields[] = [
                'key' => $field['key'],
                'label' => $field['label'],
                'type' => $field['type'],
                'options' => $field['options'] ?? [],
                'required' => (bool) ($field['required'] ?? false),
            ];
        }

        return $fields;
    }

    /** @return list<Field> the account fields this form asks for, in the form's order */
    public static function accountFields(DataForm $form): array
    {
        $catalog = collect(self::accountCatalog())->keyBy('key');

        return array_values(array_filter(array_map(fn (string $key) => $catalog->get($key), $form->account_fields ?? [])));
    }

    /** @return list<Field> the object fields this form asks for: the chosen ones plus the required ones */
    public static function objectFields(DataForm $form): array
    {
        $type = $form->objectType;
        if ($type === null) {
            return [];
        }
        $chosen = $form->object_fields ?? [];

        return array_values(array_filter(self::objectCatalog($type), fn (array $field) => $field['required'] || in_array($field['key'], $chosen, true)));
    }

    /**
     * Rules of the customer's answers.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(DataForm $form): array
    {
        $rules = ['account' => ['sometimes', 'array'], 'records' => ['sometimes', 'array', 'max:'.($form->allow_multiple ? 20 : 1)]];
        foreach (self::accountFields($form) as $field) {
            $rules['account.'.$field['key']] = ['sometimes', 'nullable', ...self::typeRules($field)];
        }
        if ($form->objectType !== null) {
            $rules['records.*'] = ['array'];
            $rules['records.*.id'] = ['sometimes', 'nullable', 'integer'];
            $rules['records.*.data'] = ['required', 'array'];
            foreach (self::objectFields($form) as $field) {
                $rules['records.*.data.'.$field['key']] = [$field['required'] ? 'required' : 'nullable', ...self::typeRules($field)];
            }
        }

        return $rules;
    }

    /**
     * @param  Field  $field
     * @return list<mixed>
     */
    private static function typeRules(array $field): array
    {
        return match ($field['type']) {
            'number' => ['numeric', 'min:0', 'max:1000000'],
            'date' => ['date', 'before_or_equal:today', 'after:1900-01-01'],
            'email' => ['email', 'max:255'],
            'boolean' => ['boolean'],
            'select' => [Rule::in($field['options'])],
            default => ['string', 'max:500'],
        };
    }
}
