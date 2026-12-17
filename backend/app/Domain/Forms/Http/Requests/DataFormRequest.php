<?php

namespace App\Domain\Forms\Http\Requests;

use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Forms\Models\DataForm;
use App\Domain\Forms\Support\FormFields;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** A data form: texts, what it asks for, the customer check and how long links last. */
class DataFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can(Permissions::ACCOUNTS_MANAGE) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $tenantId = app(TenantContext::class)->id();

        return [
            'name' => ['required', 'string', 'max:160'],
            'title' => ['required', 'string', 'max:160'],
            'intro' => ['nullable', 'string', 'max:2000'],
            'thanks' => ['nullable', 'string', 'max:1000'],
            'account_fields' => ['present', 'array', 'max:30'],
            'account_fields.*' => ['string', 'distinct', Rule::in(array_column(FormFields::accountCatalog(), 'key'))],
            'object_type_id' => ['nullable', 'integer', Rule::exists('custom_object_types', 'id')->where('tenant_id', $tenantId)->where('is_catalog', false)],
            'object_fields' => ['present', 'array', 'max:40'],
            'object_fields.*' => ['string', 'distinct'],
            'allow_multiple' => ['sometimes', 'boolean'],
            'verification' => ['required', Rule::in(DataForm::VERIFICATIONS)],
            'link_days' => ['required', 'integer', 'min:1', 'max:90'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $typeId = $this->input('object_type_id');
            $objectFields = (array) $this->input('object_fields', []);
            if ($typeId === null && $this->input('account_fields', []) === []) {
                $validator->errors()->add('account_fields', 'Elige al menos un dato para pedir: de la cuenta o de un objeto.');
            }
            if ($typeId !== null) {
                $type = CustomObjectType::query()->find((int) $typeId);
                $allowed = $type === null ? [] : array_column(FormFields::objectCatalog($type), 'key');
                foreach ($objectFields as $key) {
                    if (! in_array($key, $allowed, true)) {
                        $validator->errors()->add('object_fields', "El campo {$key} no existe en el objeto o se calcula solo.");
                    }
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nombre', 'title' => 'título', 'intro' => 'texto de bienvenida', 'thanks' => 'mensaje final',
            'account_fields' => 'datos de la cuenta', 'object_type_id' => 'objeto', 'object_fields' => 'campos del objeto',
            'verification' => 'verificación', 'link_days' => 'vigencia del enlace',
        ];
    }

    /** @return array<string, mixed> */
    public function values(): array
    {
        $data = $this->validated();
        $typeId = $data['object_type_id'] ?? null;

        return [
            'name' => $data['name'],
            'title' => $data['title'],
            'intro' => $data['intro'] ?? null,
            'thanks' => $data['thanks'] ?? null,
            'account_fields' => array_values($data['account_fields']),
            'object_type_id' => $typeId,
            'object_fields' => $typeId === null ? [] : array_values($data['object_fields']),
            'allow_multiple' => (bool) ($data['allow_multiple'] ?? true),
            'verification' => $data['verification'],
            'link_days' => (int) $data['link_days'],
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }
}
