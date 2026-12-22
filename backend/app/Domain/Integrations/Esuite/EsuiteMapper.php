<?php

namespace App\Domain\Integrations\Esuite;

/**
 * Translates eSuite records into the CRM's ingestion contract
 * (docs/integrations/order-ingestion.md). Field names come from the eSuite
 * guide, checked against the test server on 2026-11-24; fields the guide
 * marks "por verificar" are read defensively.
 */
final class EsuiteMapper
{
    /**
     * /items row → product row for SyncProducts. Leaves out the fields the CRM
     * owns (recurrence type, cycle days, substitute group) so a sync never
     * overwrites what the team configured. The price is the one of the given
     * list, or the normal one when the product is not in it.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>|null
     */
    public function product(array $item, ?int $priceListId = null): ?array
    {
        $code = $this->text($item['codigointerno'] ?? null);
        $name = $this->text($item['nombre'] ?? null) ?? $this->text($item['alias'] ?? null);
        if ($code === null || $name === null) {
            return null;
        }
        $species = collect((array) ($item['etiquetas'] ?? []))
            ->filter(fn ($tag) => is_array($tag) && mb_strtoupper((string) ($tag['tipo'] ?? '')) === 'ESPECIE')
            ->map(fn (array $tag) => $this->text($tag['nombre'] ?? null))
            ->filter()->unique()->values()->all();
        $listed = EsuitePriceList::price($item, $priceListId);
        $price = $listed === null ? ($item['precio_venta_con_impuestos'] ?? null) : $listed['price'];
        $beforeTax = $listed === null ? ($item['precio_venta'] ?? null) : $listed['before_tax'];

        return array_filter([
            'external_id' => $code,
            'sku' => $code,
            'name' => mb_substr($name, 0, 255),
            'category' => $this->text($item['categoria'] ?? null),
            'brand' => $this->text($item['marca'] ?? null),
            'presentation' => $this->presentation($name),
            'is_active' => true,
            'attributes' => array_filter([
                'barcode' => $this->text($item['codigo_barras'] ?? null),
                'category_path' => $this->path($item['categoria_ruta'] ?? null),
                'species' => $species,
                'price' => is_numeric($price) ? (float) $price : null,
                'price_before_tax' => is_numeric($beforeTax) ? (float) $beforeTax : null,
                'tax_rate' => is_numeric($item['tasa_impuesto_total'] ?? null) ? (float) $item['tasa_impuesto_total'] : null,
            ], fn ($value) => $value !== null && $value !== []),
        ], fn ($value) => $value !== null);
    }

    /**
     * /providers row → account attributes. Null for rows without a document.
     *
     * @param  array<string, mixed>  $provider
     * @return array{name: string, document_type: string|null, document_number: string, email: string|null, phone: string|null, zone: string|null, preferred_channel: string}|null
     */
    public function customer(array $provider): ?array
    {
        $document = $this->text($provider['identificacion'] ?? null);
        $name = $this->text($provider['nombre'] ?? null) ?? $this->text($provider['razonsocial'] ?? null) ?? $this->text($provider['razon_social'] ?? null);
        if ($document === null || $name === null) {
            return null;
        }

        return [
            'name' => mb_substr($name, 0, 255),
            'document_type' => $this->documentType($provider['tipodocumento'] ?? $provider['tipoidentificacion'] ?? null),
            'document_number' => $document,
            'email' => $this->email($provider['contactoemail'] ?? $provider['correo'] ?? $provider['email'] ?? null),
            'phone' => $this->text($provider['telefonocelular'] ?? null) ?? $this->text($provider['celular'] ?? null) ?? $this->text($provider['telefono'] ?? null),
            'zone' => $this->text($provider['ciudad'] ?? null),
            // eSuite does not expose the channel the customer picked: start with email.
            'preferred_channel' => 'email',
        ];
    }

    /**
     * GET /invoices/?id=N → order for IngestOrders. Null when the invoice has
     * no lines or no date (nothing the CRM can learn from).
     *
     * @param  array<string, mixed>  $invoice
     * @param  list<string>  $finalConsumerIds
     * @return array<string, mixed>|null
     */
    public function order(int $id, array $invoice, array $finalConsumerIds): ?array
    {
        $receipt = is_array($invoice['recibo'] ?? null) ? $invoice['recibo'] : [];
        $date = $this->text($receipt['fecha'] ?? null) ?? $this->text($invoice['fecha'] ?? null);
        $items = [];
        foreach ((array) ($receipt['lineas'] ?? []) as $index => $line) {
            if (! is_array($line) || ! is_numeric($line['cantidad'] ?? null)) {
                continue;
            }
            $code = $this->text($line['codigo'] ?? null);
            $quantity = (float) $line['cantidad'];
            $unit = is_numeric($line['valorunidad'] ?? null) ? (float) $line['valorunidad'] : 0.0;
            $items[] = array_filter([
                'external_id' => (string) ($index + 1),
                'product_external_id' => $code,
                'sku' => $code,
                'product_name' => mb_substr($this->text($line['descripcion'] ?? null) ?? $code ?? 'Producto', 0, 255),
                'quantity' => $quantity,
                'unit_price' => $unit,
                'total' => is_numeric($line['valortotal'] ?? null) ? (float) $line['valortotal'] : $quantity * $unit,
            ], fn ($value) => $value !== null);
        }
        if ($date === null || $items === []) {
            return null;
        }

        $customer = is_array($receipt['tercero'] ?? null) ? $receipt['tercero'] : [];
        $document = $this->text($customer['identificacion'] ?? null);
        $anonymous = $document === null || in_array(preg_replace('/\D+/', '', $document), $finalConsumerIds, true);
        $number = $this->text($invoice['numero_factura'] ?? null)
            ?? (($invoice['prefijo'] ?? null) !== null && ($invoice['consecutivo'] ?? null) !== null ? $invoice['prefijo'].$invoice['consecutivo'] : null)
            ?? 'ESUITE-'.$id;

        return array_filter([
            'external_id' => $number,
            'occurred_at' => $date,
            'status' => $this->voided($invoice) ? 'cancelled' : 'completed',
            'currency' => 'COP',
            'customer' => $anonymous ? [] : array_filter([
                'name' => $this->text($customer['nombre'] ?? null),
                'document_number' => $document,
                'email' => $this->email($customer['email'] ?? null),
                'phone' => $this->text($customer['telefono'] ?? null),
            ]),
            'discount_total' => is_numeric($receipt['descuento'] ?? null) ? (float) $receipt['descuento'] : null,
            'total' => is_numeric($receipt['total'] ?? null) ? (float) $receipt['total'] : null,
            'items' => $items,
            // Ids only: no personal data is copied into the payload.
            'source_payload' => array_filter([
                'esuite_invoice_id' => $invoice['esuite_invoice_id'] ?? $id,
                'prefijo' => $invoice['prefijo'] ?? null,
                'consecutivo' => $invoice['consecutivo'] ?? null,
                'has_cufe' => filled($invoice['cufe'] ?? null),
            ], fn ($value) => $value !== null),
        ], fn ($value) => $value !== null);
    }

    /** "AGILITY GOLD GATOS X 1.5 KG" → "1.5 KG". The ERP keeps the size inside the name. */
    public function presentation(string $name): ?string
    {
        if (preg_match('/\bX\s*(\d+(?:[.,]\d+)?)\s*(KG|KGS|K|GR|GRS|G|LB|LBS|ML|L|LT|UND|UN|U)\b\.?\s*$/iu', $name, $match) === 1) {
            return str_replace(',', '.', $match[1]).' '.mb_strtoupper($match[2]);
        }

        return null;
    }

    /**
     * The guide asks whether voided invoices can be told apart: read the usual flags if they come.
     *
     * @param  array<string, mixed>  $invoice
     */
    private function voided(array $invoice): bool
    {
        foreach (['anulada', 'anulado'] as $flag) {
            if (($invoice[$flag] ?? false) === true) {
                return true;
            }
        }
        $state = mb_strtoupper((string) ($invoice['estado'] ?? ''));

        return str_contains($state, 'ANUL');
    }

    private function path(mixed $value): ?string
    {
        if (is_array($value)) {
            $parts = array_filter(array_map(fn ($part) => is_array($part) ? $this->text($part['nombre'] ?? null) : $this->text($part), $value));

            return $parts === [] ? null : implode(' > ', $parts);
        }

        return $this->text($value);
    }

    private function documentType(mixed $value): ?string
    {
        $type = $this->text($value);

        return $type === null ? null : mb_strtolower(mb_substr($type, 0, 20));
    }

    private function email(mixed $value): ?string
    {
        $email = $this->text($value);

        return $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_strtolower($email) : null;
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
