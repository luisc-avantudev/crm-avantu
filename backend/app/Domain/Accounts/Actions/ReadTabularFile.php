<?php

namespace App\Domain\Accounts\Actions;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

final class ReadTabularFile
{
    /** @return list<string> */
    public function headers(string $contents, string $extension): array
    {
        $rows = $this->matrix($contents, $extension);
        $headers = array_map(static fn ($value) => trim((string) $value), $rows[0] ?? []);
        if ($headers === [] || count(array_filter($headers, static fn (string $header) => $header !== '')) !== count($headers)) {
            throw new RuntimeException('El archivo debe tener encabezados válidos en la primera fila.');
        }
        if (count(array_unique($headers)) !== count($headers)) {
            throw new RuntimeException('Los encabezados del archivo deben ser únicos.');
        }

        return $headers;
    }

    /** @return iterable<array<string, string>> */
    public function rows(string $contents, string $extension): iterable
    {
        $matrix = $this->matrix($contents, $extension);
        $headers = array_map(static fn ($value) => trim((string) $value), array_shift($matrix) ?? []);
        foreach ($matrix as $row) {
            if (count(array_filter($row, static fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }
            $row = array_slice(array_pad($row, count($headers), ''), 0, count($headers));
            yield array_combine($headers, array_map(static fn ($value) => trim((string) $value), $row));
        }
    }

    /** @return list<list<string>> */
    private function matrix(string $contents, string $extension): array
    {
        return strtolower($extension) === 'xlsx' ? $this->xlsx($contents) : $this->csv($contents);
    }

    /** @return list<list<string>> */
    private function csv(string $contents): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
        $firstLine = strtok($contents, "\r\n") ?: '';
        $delimiter = ',';
        foreach ([';', "\t", '|'] as $candidate) {
            if (substr_count($firstLine, $candidate) > substr_count($firstLine, $delimiter)) {
                $delimiter = $candidate;
            }
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('No se pudo leer el archivo.');
        }
        fwrite($stream, $contents);
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $rows[] = array_map(static fn ($value) => (string) ($value ?? ''), $row);
        }
        fclose($stream);

        return $rows;
    }

    /** @return list<list<string>> */
    private function xlsx(string $contents): array
    {
        $temporary = tempnam(sys_get_temp_dir(), 'crm-xlsx-');
        if ($temporary === false) {
            throw new RuntimeException('No se pudo preparar el archivo de Excel.');
        }
        file_put_contents($temporary, $contents);
        $zip = new ZipArchive;
        if ($zip->open($temporary) !== true) {
            @unlink($temporary);
            throw new RuntimeException('El archivo XLSX no se puede abrir.');
        }

        try {
            $shared = [];
            $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
            if (is_string($sharedXml)) {
                $sharedRoot = simplexml_load_string($sharedXml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
                if ($sharedRoot instanceof SimpleXMLElement) {
                    foreach ($sharedRoot->xpath('//*[local-name()="si"]') ?: [] as $item) {
                        $shared[] = implode('', array_map('strval', $item->xpath('.//*[local-name()="t"]') ?: []));
                    }
                }
            }
            $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
            if (! is_string($sheet)) {
                throw new RuntimeException('El archivo XLSX no contiene una primera hoja legible.');
            }
            $root = simplexml_load_string($sheet, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            if (! $root instanceof SimpleXMLElement) {
                throw new RuntimeException('La primera hoja del archivo XLSX está dañada.');
            }
            $rows = [];
            foreach ($root->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $row) {
                $cells = [];
                foreach ($row->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                    $column = preg_replace('/[0-9]/', '', (string) $cell['r']);
                    $index = $this->columnIndex((string) $column);
                    $type = (string) $cell['t'];
                    $valueNode = $cell->xpath('./*[local-name()="v"]')[0] ?? null;
                    $value = $type === 'inlineStr'
                        ? implode('', array_map('strval', $cell->xpath('.//*[local-name()="t"]') ?: []))
                        : (string) ($valueNode ?? '');
                    if ($type === 's') {
                        $value = $shared[(int) $value] ?? '';
                    } elseif ($type === 'b') {
                        $value = $value === '1' ? 'true' : 'false';
                    }
                    $cells[$index] = $value;
                }
                if ($cells !== []) {
                    $rows[] = array_map(static fn ($value) => (string) $value, array_values(array_replace(array_fill(0, max(array_keys($cells)) + 1, ''), $cells)));
                }
            }

            return $rows;
        } finally {
            $zip->close();
            @unlink($temporary);
        }
    }

    private function columnIndex(string $letters): int
    {
        $index = 0;
        foreach (str_split(strtoupper($letters)) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return $index - 1;
    }
}
