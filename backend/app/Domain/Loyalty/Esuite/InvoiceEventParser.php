<?php

namespace App\Domain\Loyalty\Esuite;

use App\Domain\Integrations\Esuite\EsuiteMapper;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * The only place that knows the JSON of eSuite's webhook. eSuite has not
 * confirmed it: this assumes the event carries the invoice as GET /invoices
 * returns it, alone or inside `data`. When the real event is known, change this
 * class (and its test); nothing else reads the payload. Events already received
 * keep their body and can be processed again.
 */
final class InvoiceEventParser
{
    public function __construct(private readonly EsuiteMapper $mapper) {}

    /** Null when the body is not an invoice this class can read. */
    public function parse(string $body, string $timezone): ?InvoiceEvent
    {
        $json = json_decode($body, true);
        if (! is_array($json)) {
            return null;
        }
        $invoice = is_array($json['data'] ?? null) ? $json['data'] : $json;
        $receipt = is_array($invoice['recibo'] ?? null) ? $invoice['recibo'] : [];
        $customer = is_array($receipt['tercero'] ?? null) ? $receipt['tercero'] : [];

        // Same number the invoice sync uses for orders (EsuiteMapper::order).
        $id = $this->text($invoice['esuite_invoice_id'] ?? null);
        $number = $this->text($invoice['numero_factura'] ?? null)
            ?? (isset($invoice['prefijo'], $invoice['consecutivo']) ? $this->text($invoice['prefijo'].$invoice['consecutivo']) : null)
            ?? ($id === null ? null : 'ESUITE-'.$id);
        if ($number === null) {
            return null;
        }

        $lines = [];
        foreach ((array) ($receipt['lineas'] ?? []) as $line) {
            $code = is_array($line) ? $this->text($line['codigo'] ?? null) : null;
            if ($code !== null && is_numeric($line['cantidad'] ?? null) && is_numeric($line['valortotal'] ?? null)) {
                $lines[] = ['code' => $code, 'quantity' => (float) $line['cantidad'], 'total' => (float) $line['valortotal']];
            }
        }

        return new InvoiceEvent(
            number: $number,
            document: $this->text($customer['identificacion'] ?? null),
            total: is_numeric($receipt['total'] ?? null) ? (float) $receipt['total'] : null,
            occurredAt: $this->date($receipt['fecha'] ?? $invoice['fecha'] ?? null, $timezone),
            voided: $this->mapper->voided($invoice),
            lines: $lines,
        );
    }

    /** Dates without an offset are the company's local time. */
    private function date(mixed $value, string $timezone): ?CarbonImmutable
    {
        $text = $this->text($value);
        try {
            return $text === null ? null : CarbonImmutable::parse($text, $timezone)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function text(mixed $value): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : $text;
    }
}
