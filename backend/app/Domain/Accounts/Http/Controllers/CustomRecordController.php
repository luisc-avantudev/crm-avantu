<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Actions\ResolveCalculatedFields;
use App\Domain\Accounts\Http\Resources\CustomRecordResource;
use App\Domain\Accounts\Models\CustomObjectType;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** @tags Registros personalizados */
class CustomRecordController extends Controller
{
    public function index(Request $request, string $object): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $type = $this->objectType($object);
        $query = $type->records()->with('account')->orderByDesc('updated_at');

        if ($request->filled('account_id')) {
            $query->where('account_id', $request->integer('account_id'));
        }
        if ($request->filled('field') && $request->filled('value')) {
            $field = $request->string('field')->toString();
            abort_unless(collect($type->fields)->contains(fn (array $definition) => $definition['key'] === $field), 422, 'El campo de filtro no existe.');
            $query->whereRaw('data ->> ? = ?', [$field, $request->string('value')->toString()]);
        }
        if ($request->filled('search')) {
            $search = '%'.$request->string('search')->trim()->toString().'%';
            $query->where(function ($query) use ($type, $search): void {
                foreach ($type->fields as $field) {
                    if (in_array($field['type'] ?? '', ['text', 'email', 'select'], true)) {
                        $query->orWhereRaw('data ->> ? ILIKE ?', [$field['key'], $search]);
                    }
                }
            });
        }

        return CustomRecordResource::collection($query->paginate(min(100, max(1, $request->integer('per_page', 25)))));
    }

    public function store(Request $request, string $object, ResolveCalculatedFields $calculations): CustomRecordResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $type = $this->objectType($object);
        $data = $request->validate($this->recordRules($type));
        $values = $this->userValues($type, $data['data']);
        $values = $calculations->handle($type->fields, $values);
        $record = $type->records()->create([
            'account_id' => $data['account_id'] ?? null,
            'data' => $values,
        ]);

        return new CustomRecordResource($record->load('account'));
    }

    public function update(Request $request, string $object, int $record, ResolveCalculatedFields $calculations): CustomRecordResource
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $type = $this->objectType($object);
        $customRecord = $type->records()->findOrFail($record);
        $data = $request->validate($this->recordRules($type, updating: true));
        $values = array_merge($customRecord->data ?? [], $this->userValues($type, $data['data'] ?? []));
        $values = $calculations->handle($type->fields, $values);

        $customRecord->update([
            'account_id' => $data['account_id'] ?? $customRecord->account_id,
            'data' => $values,
        ]);

        return new CustomRecordResource($customRecord->refresh()->load('account'));
    }

    public function destroy(string $object, int $record): Response
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $this->objectType($object)->records()->findOrFail($record)->delete();

        return response()->noContent();
    }

    private function objectType(string $key): CustomObjectType
    {
        return CustomObjectType::query()->where('key', $key)->firstOrFail();
    }

    /** @return array<string, list<mixed>> */
    private function recordRules(CustomObjectType $type, bool $updating = false): array
    {
        $tenantId = app(TenantContext::class)->id();
        $rules = [
            'account_id' => [$type->is_catalog ? 'nullable' : ($updating ? 'sometimes' : 'required'), 'integer', Rule::exists('accounts', 'id')->where('tenant_id', $tenantId)],
            'data' => [$updating ? 'sometimes' : 'required', 'array:'.implode(',', array_column($type->fields, 'key'))],
        ];
        foreach ($type->fields as $field) {
            $key = 'data.'.$field['key'];
            if (($field['type'] ?? null) === 'calculated') {
                $rules[$key] = ['prohibited'];

                continue;
            }
            $rules[$key] = [
                $updating ? 'sometimes' : (($field['required'] ?? false) ? 'required' : 'nullable'),
                match ($field['type']) {
                    'number' => 'numeric',
                    'date' => 'date',
                    'email' => 'email',
                    'boolean' => 'boolean',
                    'select' => Rule::in($field['options'] ?? []),
                    default => 'string',
                },
            ];
        }

        return $rules;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function userValues(CustomObjectType $type, array $input): array
    {
        $calculated = collect($type->fields)->filter(fn (array $field) => ($field['type'] ?? null) === 'calculated')->pluck('key')->all();

        return array_diff_key($input, array_flip($calculated));
    }
}
