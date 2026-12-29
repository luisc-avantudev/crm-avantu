<?php

namespace App\Domain\Accounts\Jobs;

use App\Domain\Accounts\Actions\DuplicateAccounts;
use App\Domain\Accounts\Actions\ReadTabularFile;
use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\DataImport;
use App\Domain\Accounts\Models\FieldDefinition;
use App\Domain\Accounts\Validation\AccountCustomFieldRules;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class ImportAccountsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $importId) {}

    public function handle(ReadTabularFile $reader, AccountCustomFieldRules $fieldRules, DuplicateAccounts $duplicates): void
    {
        $import = DataImport::query()->findOrFail($this->importId);
        $import->update(['status' => 'processing', 'errors' => []]);
        $contents = Storage::disk('tenant')->get($import->path) ?? throw new \RuntimeException('El archivo de la importación ya no existe.');
        $mapping = $import->mapping ?? [];
        $fieldDefinitions = FieldDefinition::query()->where('entity_type', 'account')->where('is_active', true)->get()->keyBy('key');
        $total = 0;
        $imported = 0;
        $failed = 0;
        $errors = [];

        foreach ($reader->rows($contents, $import->extension) as $row) {
            $total++;
            try {
                DB::transaction(function () use ($row, $mapping, $fieldDefinitions, $fieldRules, $duplicates): void {
                    $type = strtolower($this->mapped($row, $mapping['account']['type'] ?? null));
                    $type = match ($type) {
                        '', 'persona', 'person' => 'person',
                        'empresa', 'organizacion', 'organización', 'organization', 'company' => 'organization',
                        default => $type,
                    };
                    $custom = [];
                    foreach ($mapping['custom_fields'] ?? [] as $key => $header) {
                        $value = $this->mapped($row, $header);
                        $definition = $fieldDefinitions->get($key);
                        if ($definition === null || $value === '') {
                            $custom[$key] = null;

                            continue;
                        }
                        $custom[$key] = match ($definition->type) {
                            'boolean' => in_array(mb_strtolower($value), ['1', 'true', 'yes', 'si', 'sí'], true),
                            'date' => is_numeric($value) ? CarbonImmutable::createStrict(1899, 12, 30)->addDays((int) $value)->toDateString() : $value,
                            default => $value,
                        };
                    }
                    $accountData = [
                        'type' => $type,
                        'name' => $this->mapped($row, $mapping['account']['name'] ?? null),
                        'email' => $this->nullable($this->mapped($row, $mapping['account']['email'] ?? null)),
                        'phone' => $this->nullable($this->mapped($row, $mapping['account']['phone'] ?? null)),
                        'document_type' => $this->documentType($this->mapped($row, $mapping['account']['document_type'] ?? null)),
                        'document_number' => $this->nullable($this->mapped($row, $mapping['account']['document_number'] ?? null)),
                        'custom_fields' => $custom,
                    ];
                    $validated = Validator::make($accountData, [
                        'type' => ['required', 'in:person,organization'],
                        'name' => ['required', 'string', 'max:255'],
                        'email' => ['nullable', 'email', 'max:255'],
                        'phone' => ['nullable', 'string', 'max:40'],
                        'document_type' => ['nullable', 'string', 'max:30'],
                        'document_number' => ['nullable', 'string', 'max:80'],
                    ] + $fieldRules->rules())->validate();
                    // Also catches a document repeated inside the file: the first row is already saved.
                    $duplicates->assertNone($validated['document_number'] ?? null);
                    $account = Account::query()->create($validated);

                    $contactMap = $mapping['contact'] ?? [];
                    $firstName = $this->mapped($row, $contactMap['first_name'] ?? null);
                    if ($firstName !== '') {
                        $contact = [
                            'first_name' => $firstName,
                            'last_name' => $this->nullable($this->mapped($row, $contactMap['last_name'] ?? null)),
                            'email' => $this->nullable($this->mapped($row, $contactMap['email'] ?? null)),
                            'phone' => $this->nullable($this->mapped($row, $contactMap['phone'] ?? null)),
                        ];
                        Validator::make($contact, [
                            'first_name' => ['required', 'string', 'max:255'],
                            'last_name' => ['nullable', 'string', 'max:255'],
                            'email' => ['nullable', 'email', 'max:255'],
                            'phone' => ['nullable', 'string', 'max:40'],
                        ])->validate();
                        $account->contacts()->create($contact);
                    }
                });
                $imported++;
            } catch (Throwable $exception) {
                $failed++;
                if (count($errors) < 200) {
                    $message = $exception instanceof ValidationException ? collect($exception->errors())->flatten()->first() : null;
                    $errors[] = ['row' => $total + 1, 'message' => $message ?: $exception->getMessage()];
                }
            }

            if ($total % 100 === 0) {
                $import->update(['total_rows' => $total, 'imported_rows' => $imported, 'failed_rows' => $failed, 'errors' => $errors]);
            }
        }

        $import->update([
            'status' => $failed === 0 ? 'completed' : 'completed_with_errors',
            'total_rows' => $total,
            'imported_rows' => $imported,
            'failed_rows' => $failed,
            'errors' => $errors,
            'completed_at' => now(),
        ]);
        Storage::disk('tenant')->delete($import->path);
    }

    public function failed(Throwable $exception): void
    {
        DataImport::query()->whereKey($this->importId)->update([
            'status' => 'failed',
            'errors' => [['row' => 0, 'message' => 'No se pudo leer el archivo de importación.']],
            'completed_at' => now(),
        ]);
    }

    /**
     * @param  array<string, string>  $row
     */
    private function mapped(array $row, ?string $header): string
    {
        return $header === null ? '' : trim((string) ($row[$header] ?? ''));
    }

    /** The codes the account form uses; anything else is kept as written. */
    private function documentType(string $value): ?string
    {
        $value = mb_strtolower($value);

        return match (str_replace('.', '', $value)) {
            '' => null,
            'cc', 'cedula', 'cédula', 'cedula de ciudadania', 'cédula de ciudadanía' => 'cc',
            'ce', 'cedula de extranjeria', 'cédula de extranjería' => 'ce',
            'nit' => 'nit',
            'pasaporte', 'passport' => 'passport',
            default => $value,
        };
    }

    private function nullable(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
