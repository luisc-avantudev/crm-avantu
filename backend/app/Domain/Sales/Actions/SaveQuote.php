<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Accounts\Models\PriceListItem;
use App\Domain\Accounts\Models\Product;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Sales\Models\Opportunity;
use App\Domain\Sales\Models\Quote;
use App\Domain\Sales\Support\SalesSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates or updates a draft quote with its lines.
 *
 * A line with a product and no unit price takes the price of the quote's
 * price list, else the connector's price (the snapshot connector reads the
 * CRM price lists). Per line: subtotal = quantity × unit price, the discount
 * is a percentage of it, the tax a percentage of what remains. Numbers are
 * consecutive per tenant with the configured prefix (COT-000001).
 */
final class SaveQuote
{
    public function __construct(private readonly TenantContext $context, private readonly ConnectorManager $connectors) {}

    /** @param array<string, mixed> $data */
    public function handle(array $data, ?Quote $quote = null): Quote
    {
        if ($quote !== null && ! $quote->isEditable()) {
            throw ValidationException::withMessages(['quote' => 'Solo se puede editar una cotización en borrador.']);
        }
        $tenant = $this->context->getOrFail();
        $settings = SalesSettings::of($tenant);

        return DB::transaction(function () use ($data, $quote, $tenant, $settings): Quote {
            $opportunity = isset($data['opportunity_id']) ? Opportunity::query()->findOrFail((int) $data['opportunity_id']) : null;
            $attributes = array_intersect_key($data, array_flip(['opportunity_id', 'account_id', 'contact_id', 'price_list_id', 'valid_until', 'notes', 'terms']));
            if ($opportunity !== null) {
                $attributes['account_id'] ??= $opportunity->account_id;
                $attributes['contact_id'] ??= $opportunity->contact_id;
            }
            if (isset($attributes['account_id'], $opportunity) && (int) $attributes['account_id'] !== $opportunity->account_id) {
                throw ValidationException::withMessages(['opportunity_id' => 'La oportunidad es de otra cuenta.']);
            }

            if ($quote === null) {
                if (! isset($attributes['account_id'])) {
                    throw ValidationException::withMessages(['account_id' => 'Elige la cuenta de la cotización.']);
                }
                $issued = now()->setTimezone($tenant->timezone);
                $quote = new Quote([
                    'number' => $this->nextNumber($settings->quotePrefix),
                    'status' => 'draft',
                    'currency' => $tenant->currency,
                    'issued_on' => $issued->toDateString(),
                    'valid_until' => $issued->copy()->addDays($settings->quoteValidityDays)->toDateString(),
                    'terms' => $settings->quoteTerms,
                    'created_by' => auth()->id(),
                ]);
            }
            $quote->fill($attributes);
            $quote->save();

            if (array_key_exists('items', $data)) {
                $quote->items()->delete();
                $lines = $data['items'];
                // validated() can return the list out of order when some lines lack a key.
                ksort($lines);
                foreach (array_values($lines) as $position => $line) {
                    $quote->items()->create($this->line($line, $quote, $settings, $position));
                }
            }
            $this->totals($quote);

            return $quote->refresh();
        });
    }

    /** Recomputes the quote totals from its lines. */
    public function totals(Quote $quote): void
    {
        $items = $quote->items()->get();
        $quote->update([
            'subtotal' => round($items->sum(fn ($item) => (float) $item->subtotal), 2),
            'discount_total' => round($items->sum(fn ($item) => (float) $item->discount), 2),
            'tax_total' => round($items->sum(fn ($item) => (float) $item->tax), 2),
            'total' => round($items->sum(fn ($item) => (float) $item->total), 2),
        ]);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function line(array $line, Quote $quote, SalesSettings $settings, int $position): array
    {
        $product = isset($line['product_id']) ? Product::query()->findOrFail((int) $line['product_id']) : null;
        $listPrice = $product !== null ? $this->price($product, $quote) : null;
        if (! isset($line['unit_price']) && $listPrice === null) {
            throw ValidationException::withMessages(["items.{$position}.unit_price" => 'El producto no tiene precio en la lista elegida: escribe el precio.']);
        }
        $quantity = (float) $line['quantity'];
        $unit = isset($line['unit_price']) ? (float) $line['unit_price'] : (float) $listPrice;
        $discountPercent = (float) ($line['discount_percent'] ?? 0);
        $taxPercent = isset($line['tax_percent']) ? (float) $line['tax_percent'] : $settings->defaultTaxPercent;
        $subtotal = round($quantity * $unit, 2);
        $discount = round($subtotal * $discountPercent / 100, 2);
        $tax = round(($subtotal - $discount) * $taxPercent / 100, 2);

        return [
            'product_id' => $product?->id,
            'sku' => $product->sku ?? ($line['sku'] ?? null),
            'description' => ($line['description'] ?? null) ?: ($product !== null ? trim($product->name.' '.($product->presentation ?? '')) : 'Producto'),
            'quantity' => $quantity,
            'list_price' => $listPrice ?? $unit,
            'unit_price' => $unit,
            'discount_percent' => $discountPercent,
            'tax_percent' => $taxPercent,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'tax' => $tax,
            'total' => round($subtotal - $discount + $tax, 2),
            'position' => $position,
        ];
    }

    private function price(Product $product, Quote $quote): ?float
    {
        if ($quote->price_list_id !== null) {
            $price = PriceListItem::query()->where('price_list_id', $quote->price_list_id)->where('product_id', $product->id)->value('unit_price');

            return $price !== null ? (float) $price : null;
        }
        $key = $this->connectors->productKey() === 'external_id' ? $product->external_id : $product->sku;
        if ($key === null || $key === '') {
            return null;
        }
        try {
            $price = $this->connectors->prices()->prices([$key], $quote->account?->document_number)[$key] ?? null;

            return $price === null ? null : ($price->listPrice ?? $price->price);
        } catch (ConnectorUnavailable) {
            return null;
        }
    }

    private function nextNumber(string $prefix): string
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['quote-number:'.$this->context->id()]);
        $last = Quote::query()->where('number', 'like', str_replace(['%', '_'], ['\%', '\_'], $prefix).'%')
            ->orderByRaw('length(number) DESC, number DESC')->value('number');
        $sequence = $last !== null ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT);
    }
}
