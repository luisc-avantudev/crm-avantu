<?php

namespace App\Domain\Sales\Support;

use App\Domain\Sales\Models\Quote;
use App\Domain\Tenancy\Models\Tenant;
use NumberFormatter;

/** Draws a quote as an A4 PDF: header, customer, lines, totals, notes and terms. */
final class QuotePdf
{
    private const MARGIN = 48.0;

    private const INK = [0.07, 0.11, 0.24];

    private const MUTED = [0.4, 0.45, 0.53];

    private const BRAND = [0.05, 0.16, 0.36];

    /** Column right edges (description starts at the margin). */
    private const COLUMNS = ['quantity' => 300.0, 'price' => 375.0, 'discount' => 415.0, 'tax' => 450.0, 'total' => 547.28];

    private PdfDocument $pdf;

    private float $y = 0;

    private Tenant $tenant;

    public function render(Quote $quote, Tenant $tenant): string
    {
        $this->pdf = new PdfDocument;
        $this->tenant = $tenant;
        $quote->loadMissing(['items', 'account', 'contact', 'creator']);

        $this->pdf->addPage();
        $this->header($quote);
        $this->customer($quote);
        $this->tableHeader();
        foreach ($quote->items as $item) {
            $lines = $this->pdf->wrap($item->description.($item->sku ? " ({$item->sku})" : ''), self::COLUMNS['quantity'] - self::MARGIN - 40, 9);
            $this->ensureSpace(count($lines) * 12 + 8, withTableHeader: true);
            $top = $this->y;
            foreach ($lines as $index => $text) {
                $this->pdf->text(self::MARGIN, $top + $index * 12, $text, 9, color: self::INK);
            }
            $this->pdf->text(self::COLUMNS['quantity'], $top, $this->number((float) $item->quantity), 9, align: 'right');
            $this->pdf->text(self::COLUMNS['price'], $top, $this->money((float) $item->unit_price, $quote->currency), 9, align: 'right');
            $this->pdf->text(self::COLUMNS['discount'], $top, $this->percent((float) $item->discount_percent), 9, align: 'right');
            $this->pdf->text(self::COLUMNS['tax'], $top, $this->percent((float) $item->tax_percent), 9, align: 'right');
            $this->pdf->text(self::COLUMNS['total'], $top, $this->money((float) $item->total, $quote->currency), 9, true, 'right');
            $this->y = $top + count($lines) * 12 + 6;
            $this->pdf->line(self::MARGIN, $this->y - 9, PdfDocument::WIDTH - self::MARGIN, $this->y - 9);
        }
        $this->totals($quote);
        $this->block('Notas', $quote->notes);
        $this->block('Condiciones', $quote->terms);
        $this->footer($quote);

        return $this->pdf->output();
    }

    private function header(Quote $quote): void
    {
        $this->pdf->rect(0, 0, PdfDocument::WIDTH, 6, self::BRAND);
        $this->pdf->text(self::MARGIN, 58, $this->tenant->name, 18, true, color: self::BRAND);
        $right = PdfDocument::WIDTH - self::MARGIN;
        $this->pdf->text($right, 52, 'COTIZACIÓN', 11, true, 'right', self::MUTED);
        $this->pdf->text($right, 70, $quote->number, 16, true, 'right', self::INK);
        $this->pdf->text($right, 88, 'Fecha: '.$quote->issued_on->format('d/m/Y'), 9, align: 'right', color: self::MUTED);
        if ($quote->valid_until !== null) {
            $this->pdf->text($right, 101, 'Válida hasta: '.$quote->valid_until->format('d/m/Y'), 9, align: 'right', color: self::MUTED);
        }
        $this->y = 128;
    }

    private function customer(Quote $quote): void
    {
        $this->pdf->text(self::MARGIN, $this->y, 'CLIENTE', 8, true, color: self::MUTED);
        $this->y += 15;
        $this->pdf->text(self::MARGIN, $this->y, (string) $quote->account?->name, 11, true, color: self::INK);
        $details = array_filter([
            $quote->account?->document_number ? mb_strtoupper((string) $quote->account->document_type).' '.$quote->account->document_number : null,
            $quote->contact !== null ? trim('Atención: '.$quote->contact->first_name.' '.($quote->contact->last_name ?? '')) : null,
            $quote->contact->email ?? $quote->account?->email,
            $quote->contact->phone ?? $quote->account?->phone,
        ]);
        foreach ($details as $detail) {
            $this->y += 13;
            $this->pdf->text(self::MARGIN, $this->y, trim((string) $detail), 9, color: self::MUTED);
        }
        if ($quote->creator !== null) {
            $this->pdf->text(PdfDocument::WIDTH - self::MARGIN, 143, 'Asesor: '.$quote->creator->name, 9, align: 'right', color: self::MUTED);
        }
        $this->y += 30;
    }

    private function tableHeader(): void
    {
        $this->pdf->rect(self::MARGIN - 6, $this->y - 13, PdfDocument::WIDTH - 2 * self::MARGIN + 12, 20, [0.94, 0.96, 0.98]);
        $this->pdf->text(self::MARGIN, $this->y, 'Descripción', 8, true, color: self::MUTED);
        foreach (['quantity' => 'Cant.', 'price' => 'Precio unit.', 'discount' => 'Desc.', 'tax' => 'Imp.', 'total' => 'Total'] as $column => $label) {
            $this->pdf->text(self::COLUMNS[$column], $this->y, $label, 8, true, 'right', self::MUTED);
        }
        $this->y += 22;
    }

    private function totals(Quote $quote): void
    {
        $this->ensureSpace(90);
        $this->y += 8;
        $rows = [['Subtotal', (float) $quote->subtotal]];
        if ((float) $quote->discount_total > 0) {
            $rows[] = ['Descuentos', -(float) $quote->discount_total];
        }
        if ((float) $quote->tax_total > 0) {
            $rows[] = ['Impuestos', (float) $quote->tax_total];
        }
        $labels = self::COLUMNS['discount'];
        foreach ($rows as [$label, $amount]) {
            $this->pdf->text($labels, $this->y, $label, 9, align: 'right', color: self::MUTED);
            $this->pdf->text(self::COLUMNS['total'], $this->y, $this->money($amount, $quote->currency), 9, align: 'right');
            $this->y += 15;
        }
        $this->pdf->rect($labels - 60, $this->y - 12, self::COLUMNS['total'] - $labels + 66, 24, self::BRAND);
        $this->pdf->text($labels, $this->y + 4, 'Total', 11, true, 'right', [1, 1, 1]);
        $this->pdf->text(self::COLUMNS['total'], $this->y + 4, $this->money((float) $quote->total, $quote->currency), 11, true, 'right', [1, 1, 1]);
        $this->y += 40;
    }

    private function block(string $title, ?string $text): void
    {
        if ($text === null || trim($text) === '') {
            return;
        }
        $lines = $this->pdf->wrap($text, PdfDocument::WIDTH - 2 * self::MARGIN, 9);
        $this->ensureSpace(min(count($lines), 6) * 12 + 20);
        $this->pdf->text(self::MARGIN, $this->y, mb_strtoupper($title), 8, true, color: self::MUTED);
        $this->y += 14;
        foreach ($lines as $line) {
            $this->ensureSpace(12);
            $this->pdf->text(self::MARGIN, $this->y, $line, 9, color: self::INK);
            $this->y += 12;
        }
        $this->y += 12;
    }

    private function footer(Quote $quote): void
    {
        $pages = $this->pdf->pageCount();
        for ($page = 0; $page < $pages; $page++) {
            $this->pdf->setPage($page);
            $this->pdf->line(self::MARGIN, PdfDocument::HEIGHT - 40, PdfDocument::WIDTH - self::MARGIN, PdfDocument::HEIGHT - 40);
            $this->pdf->text(self::MARGIN, PdfDocument::HEIGHT - 26, $this->tenant->name.' · '.$quote->number, 8, color: self::MUTED);
            $this->pdf->text(PdfDocument::WIDTH - self::MARGIN, PdfDocument::HEIGHT - 26, 'Página '.($page + 1).' de '.$pages, 8, align: 'right', color: self::MUTED);
        }
    }

    private function ensureSpace(float $height, bool $withTableHeader = false): void
    {
        if ($this->y + $height <= PdfDocument::HEIGHT - 60) {
            return;
        }
        $this->pdf->addPage();
        $this->y = 60;
        if ($withTableHeader) {
            $this->tableHeader();
        }
    }

    private function money(float $amount, string $currency): string
    {
        $formatter = new NumberFormatter($this->tenant->locale, NumberFormatter::CURRENCY);
        if (round($amount, 2) == round($amount)) {
            // Whole amounts (the usual case in COP) without ",00".
            $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, 0);
        }
        $formatted = $formatter->formatCurrency($amount, $currency);

        // Narrow and non-breaking spaces are not in WinAnsi.
        return str_replace(["\u{202F}", "\u{00A0}"], ' ', $formatted === false ? number_format($amount, 2) : $formatted);
    }

    private function number(float $value): string
    {
        $formatted = (new NumberFormatter($this->tenant->locale, NumberFormatter::DECIMAL))->format($value);

        return str_replace(["\u{202F}", "\u{00A0}"], ' ', $formatted === false ? (string) $value : $formatted);
    }

    private function percent(float $value): string
    {
        return $value == 0.0 ? '—' : rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',').' %';
    }
}
