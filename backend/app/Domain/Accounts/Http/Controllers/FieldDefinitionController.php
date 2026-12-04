<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Http\Resources\FieldDefinitionResource;
use App\Domain\Accounts\Models\FieldDefinition;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** @tags Campos personalizados */
class FieldDefinitionController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);

        return FieldDefinitionResource::collection(
            FieldDefinition::query()->where('entity_type', 'account')->orderBy('position')->orderBy('label')->get()
        );
    }

    public function store(Request $request): FieldDefinitionResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validate($this->rules(type: $request->string('type')->toString()));
        $data['entity_type'] = 'account';

        return new FieldDefinitionResource(FieldDefinition::query()->create($data));
    }

    public function update(Request $request, int $field): FieldDefinitionResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $record = FieldDefinition::query()->where('entity_type', 'account')->findOrFail($field);
        $data = $request->validate($this->rules($record, $request->input('type', $record->type)));
        unset($data['entity_type']);
        $record->update($data);

        return new FieldDefinitionResource($record->refresh());
    }

    public function destroy(int $field): Response
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        FieldDefinition::query()->where('entity_type', 'account')->findOrFail($field)->delete();

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private function rules(?FieldDefinition $field = null, ?string $type = null): array
    {
        $keyRule = Rule::unique('field_definitions', 'key')
            ->where('tenant_id', app(TenantContext::class)->id())
            ->where('entity_type', 'account');

        if ($field !== null) {
            $keyRule->ignore($field->getKey());
        }
        $optionsRequired = $type === 'select' && ($field === null || $field->type !== 'select');

        return [
            'key' => ['sometimes', $field === null ? 'required' : 'filled', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_]*$/', Rule::notIn(['id', 'tenant_id', 'name', 'email', 'phone', 'type', 'custom_fields']), $keyRule],
            'label' => [$field === null ? 'required' : 'sometimes', 'string', 'max:120'],
            'type' => [$field === null ? 'required' : 'sometimes', Rule::in(['text', 'number', 'date', 'boolean', 'email', 'select'])],
            'is_required' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'options' => [$optionsRequired ? 'required' : 'sometimes', 'array', 'min:'.($type === 'select' ? 1 : 0), 'max:100'],
            'options.*' => ['string', 'max:120', 'distinct'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ];
    }
}
