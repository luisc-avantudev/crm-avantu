<?php

namespace App\Domain\Accounts\Http\Controllers;

use App\Domain\Accounts\Actions\ReadTabularFile;
use App\Domain\Accounts\Http\Resources\DataImportResource;
use App\Domain\Accounts\Jobs\ImportAccountsJob;
use App\Domain\Accounts\Models\DataImport;
use App\Domain\Accounts\Models\FieldDefinition;
use App\Domain\Identity\Permissions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** @tags Importación */
class DataImportController extends Controller
{
    public function preview(Request $request, ReadTabularFile $reader): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $data = $request->validate(['file' => ['required', 'file', 'max:10240', 'mimes:csv,txt,xlsx']]);
        $file = $data['file'];
        $extension = strtolower($file->getClientOriginalExtension());
        $contents = $file->getContent();
        try {
            $headers = $reader->headers($contents, $extension);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }

        $name = Str::uuid().'.'.$extension;
        $path = $file->storeAs('imports', $name, 'tenant');
        if (! is_string($path)) {
            throw ValidationException::withMessages(['file' => 'No se pudo guardar el archivo.']);
        }
        $import = DataImport::query()->create([
            'uploaded_by' => $request->user()?->getKey(),
            'original_name' => $file->getClientOriginalName(),
            'path' => $path,
            'extension' => $extension,
            'headers' => $headers,
            'status' => 'awaiting_mapping',
        ]);

        return (new DataImportResource($import))->response()->setStatusCode(201);
    }

    public function process(Request $request, int $import): JsonResponse
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $record = DataImport::query()->findOrFail($import);
        abort_unless($record->status === 'awaiting_mapping', 409, 'Este archivo ya fue enviado a importación.');
        $headers = $record->headers ?? [];
        $rules = [
            'mapping' => ['required', 'array'],
            'mapping.account' => ['required', 'array'],
            'mapping.account.name' => ['required', 'string', Rule::in($headers)],
            'mapping.account.type' => ['sometimes', 'nullable', 'string', Rule::in($headers)],
            'mapping.account.email' => ['sometimes', 'nullable', 'string', Rule::in($headers)],
            'mapping.account.phone' => ['sometimes', 'nullable', 'string', Rule::in($headers)],
            'mapping.account.document_type' => ['sometimes', 'nullable', 'string', Rule::in($headers)],
            'mapping.account.document_number' => ['sometimes', 'nullable', 'string', Rule::in($headers)],
            'mapping.contact' => ['sometimes', 'array'],
            'mapping.contact.first_name' => ['sometimes', 'nullable', 'string', Rule::in($headers)],
            'mapping.contact.last_name' => ['sometimes', 'nullable', 'string', Rule::in($headers)],
            'mapping.contact.email' => ['sometimes', 'nullable', 'string', Rule::in($headers)],
            'mapping.contact.phone' => ['sometimes', 'nullable', 'string', Rule::in($headers)],
            'mapping.custom_fields' => ['sometimes', 'array'],
            'mapping.custom_fields.*' => ['string', Rule::in($headers)],
        ];
        $data = $request->validate($rules);
        $fieldKeys = array_keys($data['mapping']['custom_fields'] ?? []);
        $activeKeys = FieldDefinition::query()->where('entity_type', 'account')->where('is_active', true)->whereIn('key', $fieldKeys)->pluck('key')->all();
        if (count($activeKeys) !== count($fieldKeys)) {
            throw ValidationException::withMessages(['mapping.custom_fields' => 'El mapeo incluye un campo personalizado que no está activo.']);
        }

        $record->update(['mapping' => $data['mapping'], 'status' => 'queued']);
        ImportAccountsJob::dispatch($record->getKey());

        return (new DataImportResource($record->refresh()))->response()->setStatusCode(202);
    }

    public function show(int $import): DataImportResource
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);

        return new DataImportResource(DataImport::query()->findOrFail($import));
    }

    public function index(): AnonymousResourceCollection
    {
        Gate::authorize(Permissions::ACCOUNTS_VIEW);

        return DataImportResource::collection(DataImport::query()->latest()->paginate(25));
    }

    public function destroy(int $import): Response
    {
        Gate::authorize(Permissions::ACCOUNTS_MANAGE);
        $record = DataImport::query()->findOrFail($import);
        abort_unless($record->status === 'awaiting_mapping', 409);
        Storage::disk('tenant')->delete($record->path);
        $record->delete();

        return response()->noContent();
    }
}
