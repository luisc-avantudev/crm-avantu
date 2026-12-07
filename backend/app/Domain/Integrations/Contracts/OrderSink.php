<?php

namespace App\Domain\Integrations\Contracts;

/**
 * Receives an order created in the CRM (an accepted B2B quote) in the source
 * system, the ERP. Only connectors whose source system allows it implement it.
 */
interface OrderSink
{
    public function supportsOrders(): bool;

    /**
     * @param  array{number: string, account_ref: string|null, currency: string, notes: string|null, items: list<array{key: string|null, description: string, quantity: float, unit_price: float, discount: float, tax: float, total: float}>, subtotal: float, discount_total: float, tax_total: float, total: float}  $order
     * @return string the order id in the source system
     */
    public function submitOrder(array $order): string;
}
