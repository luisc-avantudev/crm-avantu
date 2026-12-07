<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Accounts\Models\Order;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Integrations\Support\ConnectorUnavailable;
use App\Domain\Integrations\Webhooks\WebhookPublisher;
use App\Domain\Sales\Models\Quote;
use App\Domain\Sales\Models\SalesStage;
use App\Domain\Sales\Support\SalesSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records the customer's acceptance of a quote and turns it into an order:
 *
 *  - destination "crm": an order in the CRM (source "quote", external id =
 *    quote number), which feeds purchase history, cycles and analytics;
 *  - destination "erp": the order goes to the source system through the
 *    connector (OrderSink) and the quote keeps the ERP's order id. The order
 *    then comes back with the regular order sync, so it is not created twice.
 *
 * The quote's opportunity is moved to its pipeline's won stage, with the
 * quote total as its amount. Rejecting a quote leaves the opportunity open.
 */
final class AcceptQuote
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ConnectorManager $connectors,
        private readonly MoveOpportunity $move,
        private readonly WebhookPublisher $webhooks,
        private readonly RecordSalesActivity $activity,
    ) {}

    public function handle(Quote $quote): Quote
    {
        if (! in_array($quote->status, ['draft', 'sent'], true)) {
            throw ValidationException::withMessages(['quote' => 'Esta cotización ya fue cerrada.']);
        }
        if ($quote->effectiveStatus() === 'expired') {
            throw ValidationException::withMessages(['quote' => 'La cotización venció: duplícala o cambia su vigencia antes de aceptarla.']);
        }
        $quote->loadMissing(['items.product', 'account', 'opportunity']);
        if ($quote->items->isEmpty()) {
            throw ValidationException::withMessages(['quote' => 'La cotización no tiene productos.']);
        }
        $tenant = $this->context->getOrFail();
        $toErp = SalesSettings::of($tenant)->orderDestination === 'erp';
        $reference = null;

        if ($toErp) {
            $sink = $this->connectors->orders();
            if (! $sink->supportsOrders()) {
                throw ValidationException::withMessages(['quote' => 'El conector no recibe pedidos: cambia el destino de los pedidos a «CRM» o activa los pedidos en el conector.']);
            }
            try {
                // Outside the transaction: an HTTP call must not hold row locks.
                $reference = $sink->submitOrder($this->payload($quote));
            } catch (ConnectorUnavailable $error) {
                throw ValidationException::withMessages(['quote' => $error->getMessage()]);
            }
        }

        DB::transaction(function () use ($quote, $toErp, &$reference): void {
            $order = null;
            if (! $toErp) {
                $order = Order::query()->create([
                    'source' => 'quote', 'external_id' => $quote->number, 'account_id' => $quote->account_id, 'channel' => 'b2b', 'status' => 'completed',
                    'currency' => $quote->currency, 'occurred_at' => now(), 'subtotal' => $quote->subtotal, 'discount_total' => $quote->discount_total,
                    'total' => $quote->total, 'source_payload' => ['quote_id' => $quote->id, 'tax_total' => (float) $quote->tax_total],
                ]);
                foreach ($quote->items as $item) {
                    $order->items()->create([
                        'product_id' => $item->product_id, 'sku' => $item->sku, 'product_name' => $item->description,
                        'category' => $item->product?->category, 'brand' => $item->product?->brand, 'presentation' => $item->product?->presentation,
                        'quantity' => $item->quantity, 'list_price' => $item->list_price, 'unit_price' => $item->unit_price,
                        'discount' => $item->discount, 'total' => $item->total,
                    ]);
                }
            }
            $quote->update(['status' => 'accepted', 'accepted_at' => now(), 'order_id' => $order?->id, 'erp_reference' => $reference]);

            $opportunity = $quote->opportunity;
            if ($opportunity !== null && $opportunity->status !== SalesStage::WON) {
                $won = $opportunity->pipeline?->stageOfKind(SalesStage::WON);
                $opportunity->amount = $quote->total;
                if ($won !== null) {
                    $this->move->handle($opportunity, $won);
                } else {
                    $opportunity->save();
                }
            }
            $this->activity->handle($quote->account_id, "Cotización {$quote->number} aceptada", $toErp ? "Pedido enviado al ERP: {$reference}" : 'Pedido creado en el CRM.');
        });

        $this->webhooks->publish('quote.accepted', [
            'id' => $quote->id, 'number' => $quote->number, 'account_id' => $quote->account_id, 'total' => (float) $quote->total,
            'currency' => $quote->currency, 'order_id' => $quote->order_id, 'erp_reference' => $quote->erp_reference,
        ]);
        if (! $toErp) {
            $this->webhooks->publish('orders.ingested', ['source' => 'quote', 'created' => 1, 'updated' => 0, 'unmatched' => 0, 'external_ids' => [$quote->number]]);
        }

        return $quote->refresh();
    }

    /** @return array{number: string, account_ref: string|null, currency: string, notes: string|null, items: list<array{key: string|null, description: string, quantity: float, unit_price: float, discount: float, tax: float, total: float}>, subtotal: float, discount_total: float, tax_total: float, total: float} */
    private function payload(Quote $quote): array
    {
        $keyField = $this->connectors->productKey();

        return [
            'number' => $quote->number,
            'account_ref' => $quote->account?->document_number,
            'currency' => $quote->currency,
            'notes' => $quote->notes,
            'items' => array_values($quote->items->map(fn ($item) => [
                'key' => $item->product !== null ? ($keyField === 'external_id' ? $item->product->external_id : $item->product->sku) : $item->sku,
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'tax' => (float) $item->tax,
                'total' => (float) $item->total,
            ])->all()),
            'subtotal' => (float) $quote->subtotal,
            'discount_total' => (float) $quote->discount_total,
            'tax_total' => (float) $quote->tax_total,
            'total' => (float) $quote->total,
        ];
    }
}
