<?php

namespace App\Domain\Accounts\Actions;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Order;
use App\Domain\Accounts\Models\Product;
use App\Domain\Integrations\Webhooks\WebhookPublisher;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class IngestOrders
{
    public function __construct(private readonly ResolveAccountIdentity $identity, private readonly WebhookPublisher $webhooks, private readonly DuplicateAccounts $duplicates) {}

    /**
     * @param  list<array<string, mixed>>  $orders
     * @return array{created: int, updated: int, unmatched: int, account_ids: list<int>}
     */
    public function handle(string $source, array $orders): array
    {
        $result = ['created' => 0, 'updated' => 0, 'unmatched' => 0, 'account_ids' => []];
        foreach ($orders as $payload) {
            DB::transaction(function () use ($source, $payload, &$result): void {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [app(TenantContext::class)->id().':'.$source.':'.$payload['external_id']]);
                $accountInput = $payload['customer'] ?? [];
                $this->duplicates->lock($accountInput['document_number'] ?? null);
                $matches = $this->identity->matches(
                    $accountInput['document_number'] ?? null,
                    $accountInput['email'] ?? null,
                    $accountInput['phone'] ?? null,
                    $accountInput['document_type'] ?? null,
                );
                $account = $matches->count() === 1 ? $matches->first() : null;
                if ($matches->isEmpty() && ($accountInput['name'] ?? '') !== '' && collect(['document_number', 'email', 'phone'])->contains(fn ($key) => ! empty($accountInput[$key]))) {
                    $account = Account::query()->create([
                        'type' => $accountInput['type'] ?? 'person',
                        'name' => $accountInput['name'],
                        'document_type' => isset($accountInput['document_type']) ? mb_strtolower($accountInput['document_type']) : null,
                        'document_number' => isset($accountInput['document_number']) ? mb_strtoupper(preg_replace('/[^[:alnum:]]/u', '', $accountInput['document_number']) ?? '') : null,
                        'email' => $accountInput['email'] ?? null,
                        'phone' => $accountInput['phone'] ?? null,
                        // eSuite does not say how the customer prefers to be contacted: start with email.
                        'preferred_channel' => $source === 'esuite' ? 'email' : null,
                    ]);
                }
                if ($account !== null) {
                    $account->update(array_filter([
                        'document_type' => $account->document_type ?: (isset($accountInput['document_type']) ? mb_strtolower($accountInput['document_type']) : null),
                        'document_number' => $account->document_number ?: (isset($accountInput['document_number']) ? mb_strtoupper(preg_replace('/[^[:alnum:]]/u', '', $accountInput['document_number']) ?? '') : null),
                        'email' => $account->email ?: ($accountInput['email'] ?? null),
                        'phone' => $account->phone ?: ($accountInput['phone'] ?? null),
                        'preferred_channel' => $account->preferred_channel ?: ($source === 'esuite' ? 'email' : null),
                    ], fn ($value) => $value !== null));
                }
                if ($account === null) {
                    $result['unmatched']++;
                } else {
                    $result['account_ids'][$account->id] = (int) $account->id;
                }

                $order = Order::query()->where('source', $source)->where('external_id', $payload['external_id'])->lockForUpdate()->first();
                $created = $order === null;
                $attributes = [
                    'source' => $source,
                    'external_id' => $payload['external_id'],
                    'account_id' => $account?->id,
                    'channel' => $payload['channel'] ?? null,
                    'store' => $payload['store'] ?? null,
                    'status' => $payload['status'] ?? 'completed',
                    'currency' => strtoupper($payload['currency'] ?? 'COP'),
                    // Dates without an offset are the tenant's local time.
                    'occurred_at' => Carbon::parse($payload['occurred_at'], app(TenantContext::class)->getOrFail()->timezone)->utc(),
                    'subtotal' => $payload['subtotal'] ?? array_sum(array_map(fn (array $item) => (float) ($item['list_price'] ?? $item['unit_price'] ?? 0) * (float) $item['quantity'], $payload['items'])),
                    'discount_total' => $payload['discount_total'] ?? array_sum(array_map(fn (array $item) => (float) ($item['discount'] ?? 0), $payload['items'])),
                    'total' => $payload['total'] ?? array_sum(array_map(fn (array $item) => isset($item['total']) ? (float) $item['total'] : max(0, (float) ($item['unit_price'] ?? 0) * (float) $item['quantity'] - (float) ($item['discount'] ?? 0)), $payload['items'])),
                    'margin' => $payload['margin'] ?? null,
                    'promotion' => $payload['promotion'] ?? null,
                    'source_payload' => $payload['source_payload'] ?? [],
                ];
                if ($created) {
                    $order = Order::query()->create($attributes);
                } else {
                    $order->update($attributes);
                }

                $order->items()->delete();
                foreach ($payload['items'] as $line) {
                    $product = null;
                    if (! empty($line['product_external_id'])) {
                        $product = Product::query()->where('source', $source)->where('external_id', $line['product_external_id'])->first();
                    }
                    if ($product === null && ! empty($line['sku'])) {
                        $product = Product::query()->where('sku', $line['sku'])->first();
                    }
                    if ($product === null && ! empty($line['product_name'])) {
                        $product = Product::query()->create([
                            'source' => $source,
                            'external_id' => $line['product_external_id'] ?? null,
                            'sku' => $line['sku'] ?? null,
                            'name' => $line['product_name'],
                            'category' => $line['category'] ?? null,
                            'brand' => $line['brand'] ?? null,
                            'presentation' => $line['presentation'] ?? null,
                            'recurrence_type' => $line['recurrence_type'] ?? 'occasional',
                            'cycle_days' => $line['cycle_days'] ?? null,
                            'reminder_days' => $line['reminder_days'] ?? null,
                            'substitute_group' => $line['substitute_group'] ?? null,
                            'attributes' => $line['attributes'] ?? [],
                        ]);
                    }
                    $quantity = (float) $line['quantity'];
                    $unit = (float) ($line['unit_price'] ?? 0);
                    $discount = (float) ($line['discount'] ?? 0);
                    $order->items()->create([
                        'product_id' => $product?->id,
                        'category' => $line['category'] ?? $product?->category,
                        'brand' => $line['brand'] ?? $product?->brand,
                        'presentation' => $line['presentation'] ?? $product?->presentation,
                        'pet_record_id' => $line['pet_record_id'] ?? null,
                        'external_id' => $line['external_id'] ?? null,
                        'sku' => $line['sku'] ?? $product?->sku,
                        'product_name' => $line['product_name'] ?? $product->name ?? 'Producto',
                        'quantity' => $quantity,
                        'list_price' => $line['list_price'] ?? $unit,
                        'unit_price' => $unit,
                        'discount' => $discount,
                        'total' => $line['total'] ?? ($quantity * $unit - $discount),
                        'promotion' => $line['promotion'] ?? null,
                    ]);
                }
                $result[$created ? 'created' : 'updated']++;
            });
        }
        $result['account_ids'] = array_values($result['account_ids']);
        $this->webhooks->publish('orders.ingested', [
            'source' => $source, 'created' => $result['created'], 'updated' => $result['updated'], 'unmatched' => $result['unmatched'],
            'external_ids' => array_column($orders, 'external_id'),
        ]);

        return $result;
    }
}
