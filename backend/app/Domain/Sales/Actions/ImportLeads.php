<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Accounts\Actions\ReadTabularFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Imports leads from a CSV or Excel file. Columns are recognized by their
 * header, in Spanish or English (nombre/name, empresa/company, email/correo,
 * teléfono/phone, cargo/job_title, documento/document_number, valor/value,
 * notas/notes, id/external_id). A row with an id updates that lead instead of
 * creating it again. Invalid rows are skipped and reported.
 */
final class ImportLeads
{
    public const COLUMNS = [
        'name' => ['nombre', 'name', 'nombre completo', 'contacto', 'full name'],
        'company' => ['empresa', 'company', 'compania', 'organizacion', 'razon social'],
        'email' => ['email', 'correo', 'correo electronico', 'e-mail'],
        'phone' => ['telefono', 'phone', 'celular', 'movil', 'mobile'],
        'job_title' => ['cargo', 'job title', 'job_title', 'puesto', 'title'],
        'document_type' => ['tipo de documento', 'tipo documento', 'document_type', 'document type'],
        'document_number' => ['documento', 'nit', 'document_number', 'document', 'numero de documento'],
        'estimated_value' => ['valor', 'valor estimado', 'value', 'estimated_value', 'monto'],
        'notes' => ['notas', 'notes', 'comentarios', 'observaciones'],
        'external_id' => ['id', 'external_id', 'id externo', 'codigo'],
    ];

    public function __construct(private readonly ReadTabularFile $reader, private readonly CaptureLead $capture) {}

    /** @return array{created: int, updated: int, skipped: int, errors: list<string>, columns: array<string, string>} */
    public function handle(string $contents, string $extension, ?string $fileName = null, ?int $ownerId = null): array
    {
        $headers = $this->reader->headers($contents, $extension);
        $columns = $this->columns($headers);
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [], 'columns' => $columns];
        if (! isset($columns['name']) && ! isset($columns['company'])) {
            $result['errors'][] = 'El archivo necesita una columna «nombre» o «empresa».';

            return $result;
        }

        $line = 1;
        foreach ($this->reader->rows($contents, $extension) as $row) {
            $line++;
            $data = [];
            foreach ($columns as $field => $header) {
                $value = trim((string) ($row[$header] ?? ''));
                if ($value !== '') {
                    $data[$field] = $value;
                }
            }
            $data['name'] ??= $data['company'] ?? '';
            if (isset($data['estimated_value'])) {
                $data['estimated_value'] = $this->number($data['estimated_value']);
            }
            $validator = Validator::make($data, [
                'name' => ['required', 'string', 'max:160'],
                'company' => ['nullable', 'string', 'max:160'],
                'email' => ['nullable', 'email', 'max:254'],
                'phone' => ['nullable', 'string', 'max:40'],
                'job_title' => ['nullable', 'string', 'max:120'],
                'document_type' => ['nullable', 'string', 'max:30'],
                'document_number' => ['nullable', 'string', 'max:80'],
                'estimated_value' => ['nullable', 'numeric', 'min:0'],
                'notes' => ['nullable', 'string', 'max:5000'],
                'external_id' => ['nullable', 'string', 'max:160'],
            ]);
            if ($validator->fails()) {
                $result['skipped']++;
                if (count($result['errors']) < 20) {
                    $result['errors'][] = "Fila {$line}: ".$validator->errors()->first();
                }

                continue;
            }
            $captured = $this->capture->handle('import', [...$validator->validated(), 'source_detail' => $fileName !== null ? mb_substr($fileName, 0, 160) : null, 'owner_id' => $ownerId]);
            $result[$captured['created'] ? 'created' : 'updated']++;
        }

        return $result;
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, string> lead field => file header
     */
    private function columns(array $headers): array
    {
        $columns = [];
        foreach ($headers as $header) {
            $normalized = Str::of($header)->ascii()->lower()->replace(['_', '-'], ' ')->squish()->toString();
            foreach (self::COLUMNS as $field => $aliases) {
                $candidates = array_map(fn (string $alias) => str_replace(['_', '-'], ' ', $alias), $aliases);
                if (! isset($columns[$field]) && in_array($normalized, $candidates, true)) {
                    $columns[$field] = $header;

                    break;
                }
            }
        }

        return $columns;
    }

    private function number(string $value): string
    {
        $clean = preg_replace('/[^\d,.\-]/', '', $value) ?? '';
        // 1.234.567,89 · 1.234.567 · 1,234,567.89 · 1234567
        if (preg_match('/^-?\d{1,3}(\.\d{3})+$/', $clean)) {
            $clean = str_replace('.', '', $clean);
        } elseif (preg_match('/,\d{1,2}$/', $clean)) {
            $clean = str_replace(['.', ','], ['', '.'], $clean);
        } else {
            $clean = str_replace(',', '', $clean);
        }

        return is_numeric($clean) ? $clean : $value;
    }
}
