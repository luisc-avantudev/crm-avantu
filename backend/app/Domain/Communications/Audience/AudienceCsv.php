<?php

namespace App\Domain\Communications\Audience;

use App\Domain\Forms\Models\DataForm;

/**
 * The recipients file Bridge imports: UTF-8, comma separated, headers in the
 * first row. The address column is `phone_number` (WhatsApp, SMS) or `email`,
 * then one column per personal value (mapped as `value:<column>` in Bridge).
 * Control-group accounts are not in the file.
 */
final class AudienceCsv
{
    public function __construct(private readonly AudienceValues $values) {}

    public static function addressColumn(string $channel): string
    {
        return $channel === 'email' ? 'email' : 'phone_number';
    }

    /** With a data form, each row also carries the account's personal link (column `enlace`). */
    public function build(AudienceResult $result, ?DataForm $form = null, ?int $campaignId = null): string
    {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('No se pudo generar el CSV.');
        }
        $columns = AudienceValues::keys($form !== null);
        fputcsv($stream, [self::addressColumn($result->channel), ...$columns], escape: '');
        foreach (array_chunk($result->recipients, 1000) as $chunk) {
            foreach ($this->values->for($chunk, $form, $campaignId) as $index => $values) {
                fputcsv($stream, [$chunk[$index]['address'], ...array_map(fn (string $key): string => $this->safe($values[$key] ?? ''), $columns)], escape: '');
            }
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /** Cells that a spreadsheet would run as a formula get a leading apostrophe. */
    private function safe(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@'], true) ? "'".$value : $value;
    }
}
