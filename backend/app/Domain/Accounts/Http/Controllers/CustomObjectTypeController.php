<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Actions\ResolveCalculatedFields;
use App\Domain\Accounts\Http\Resources\CustomObjectTypeResource;
use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Accounts\Support\FormulaGraph;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** @tags Objetos personalizados */
class CustomObjectTypeController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);

        return CustomObjectTypeResource::collection(
            CustomObjectType::query()->withCount('records')->orderBy('label')->get()
        );
    }

    public function store(Request $request): CustomObjectTypeResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validate($this->rules());
        FormulaGraph::validate($data['fields']);

        return new CustomObjectTypeResource(CustomObjectType::query()->create($data));
    }

    public function update(Request $request, string $object, ResolveCalculatedFields $calculations): CustomObjectTypeResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $record = CustomObjectType::query()->where('key', $object)->firstOrFail();
        $data = $request->validate($this->rules($record));
        $fields = $data['fields'] ?? $record->fields;
        FormulaGraph::validate($fields);
        DB::transaction(function () use ($record, $data, $fields, $calculations): void {
            $record->update($data);

            // Recalculate persisted calculated values so they remain filterable after formula changes.
            $record->records()->orderBy('id')->each(function ($customRecord) use ($calculations, $fields): void {
                $customRecord->update(['data' => $calculations->handle($fields, $customRecord->data ?? [])]);
            });
        });

        return new CustomObjectTypeResource($record->refresh()->loadCount('records'));
    }

    public function destroy(string $object): Response
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        CustomObjectType::query()->where('key', $object)->firstOrFail()->delete();

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private function rules(?CustomObjectType $record = null): array
    {
        $key = Rule::unique('custom_object_types', 'key')->where('tenant_id', app(TenantContext::class)->id());
        if ($record !== null) {
            $key->ignore($record->getKey());
        }

        return [
            'key' => [$record === null ? 'required' : 'sometimes', 'string', 'max:60', 'regex:/^[a-z][a-z0-9_-]*$/', $key],
            'label' => [$record === null ? 'required' : 'sometimes', 'string', 'max:120'],
            'plural_label' => [$record === null ? 'required' : 'sometimes', 'string', 'max:120'],
            'is_catalog' => ['sometimes', 'boolean'],
            'fields' => [$record === null ? 'required' : 'sometimes', 'array', 'min:1', 'max:60'],
            'fields.*.key' => ['required', 'string', 'max:80', 'regex:/^[a-z][a-z0-9_]*$/', 'distinct'],
            'fields.*.label' => ['required', 'string', 'max:120'],
            'fields.*.type' => ['required', Rule::in(['text', 'number', 'date', 'email', 'boolean', 'select', 'calculated'])],
            'fields.*.required' => ['sometimes', 'boolean'],
            'fields.*.options' => ['sometimes', 'array', 'max:100'],
            'fields.*.options.*' => ['string', 'max:120', 'distinct'],
            'fields.*.formula' => ['required_if:fields.*.type,calculated', 'array'],
            'fields.*.formula.op' => ['required_if:fields.*.type,calculated', Rule::in(['sum', 'subtract', 'multiply', 'divide', 'days_between', 'days_since', 'add_days', 'age_stage'])],
            'fields.*.formula.fields' => ['sometimes', 'array', 'min:1'],
            'fields.*.formula.fields.*' => ['string'],
            'fields.*.formula.left' => ['sometimes', 'string'],
            'fields.*.formula.right' => ['sometimes', 'string'],
            'fields.*.formula.from' => ['sometimes', 'string'],
            'fields.*.formula.to' => ['sometimes', 'string'],
            'fields.*.formula.field' => ['sometimes', 'string'],
            'fields.*.formula.date' => ['sometimes', 'string'],
            'fields.*.formula.days_field' => ['sometimes', 'string'],
            'fields.*.formula.days' => ['sometimes', 'numeric'],
            'fields.*.formula.by' => ['sometimes', 'string'],
            'fields.*.formula.stages' => ['sometimes', 'array'],
            'fields.*.formula.stages.*' => ['array', 'min:1'],
            'fields.*.formula.stages.*.*.label' => ['required', 'string', 'max:60'],
            'fields.*.formula.stages.*.*.max_months' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
