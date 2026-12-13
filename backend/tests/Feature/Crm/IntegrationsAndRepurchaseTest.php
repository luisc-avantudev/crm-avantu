<?php

use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Mail\StockAlertsMail;
use App\Domain\Integrations\Models\WebhookDelivery;
use App\Domain\Integrations\Models\WebhookEndpoint;
use App\Domain\Repurchase\Models\RepurchaseLink;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
| Phase 6: stock-aware reminders, repurchase links, prices in messages,
| reservations, cross-sell, Next Best Action, public API and outgoing webhooks.
*/

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 12:00:00');
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);

    // Two interchangeable foods; the customer buys A every 30 days.
    ($this->api)()->postJson('/api/integrations/products/sync', ['source' => 'esuite', 'products' => [
        ['external_id' => 'P1', 'sku' => 'CROQ-A', 'name' => 'Croquetas A 8 kg', 'brand' => 'Marca A', 'category' => 'Alimento', 'substitute_group' => 'adulto-8kg', 'cycle_days' => 30, 'reminder_days' => 5, 'recurrence_type' => 'consumption'],
        ['external_id' => 'P2', 'sku' => 'CROQ-B', 'name' => 'Croquetas B 8 kg', 'brand' => 'Marca B', 'category' => 'Alimento', 'substitute_group' => 'adulto-8kg'],
        ['external_id' => 'P3', 'sku' => 'SNACK-1', 'name' => 'Snack dental', 'category' => 'Snacks'],
    ]])->assertOk();
    ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => [[
        'external_id' => 'O-1', 'occurred_at' => '2026-10-31', 'store' => 'Norte',
        'customer' => ['name' => 'Ana Pérez', 'document_number' => '123', 'email' => 'ana@example.com', 'phone' => '3001112233'],
        'items' => [['product_external_id' => 'P1', 'quantity' => 2, 'unit_price' => 100000]],
    ]]])->assertOk();

    $this->account = ($this->api)()->getJson('/api/accounts')->json('data.0.id');
    $this->contact = ($this->api)()->postJson("/api/accounts/{$this->account}/contacts", ['first_name' => 'Ana', 'phone' => '3001112233', 'is_primary' => true])->json('data.id');
    ($this->api)()->putJson("/api/accounts/{$this->account}/contacts/{$this->contact}/preferences", [
        'channel' => 'whatsapp', 'consent_status' => 'granted', 'consent_source' => 'Formulario web', 'legal_basis' => 'Autorización Ley 1581',
    ])->assertSuccessful();
    $this->products = collect(($this->api)()->getJson('/api/products')->json('data'))->pluck('id', 'sku');

    $template = ($this->api)()->postJson('/api/communications/templates', [
        'key' => 'reposicion', 'name' => 'Reposición', 'channel' => 'whatsapp',
        'body' => 'Hola {{ contact.first_name }}, es hora de {{ product.name }} a {{ product.price }}. Pide aquí: {{ repurchase.link }}',
    ])->assertCreated()->json('data.id');
    ($this->api)()->postJson('/api/communications/journeys', [
        'key' => 'reposicion', 'name' => 'Reposición', 'template_id' => $template, 'anchor' => 'reminder_at', 'offset_days' => 0, 'is_active' => true,
    ])->assertCreated();
});

function repurchaseSettings(object $test, array $overrides = []): void
{
    ($test->api)()->putJson('/api/repurchase/settings', [
        'stock_check' => true, 'out_of_stock_action' => 'substitute', 'postpone_days' => 2, 'max_postpone_days' => 6,
        'low_stock_threshold' => 0, 'demand_horizon_days' => 14,
        'cart_url' => 'https://tienda.example.com/cart/add?items={items}', 'item_format' => '{key}:{quantity}', 'item_separator' => ',',
        'store_url' => 'https://tienda.example.com', 'link_days' => 30, 'price_list_key' => null,
        'delivery_conditions' => 'Domicilio gratis desde $100.000', 'delivery_by_zone' => [],
        ...$overrides,
    ])->assertOk();
}

function stock(object $test, array $levels): void
{
    ($test->api)()->postJson('/api/integrations/inventory/sync', ['source' => 'esuite', 'items' => collect($levels)->map(fn ($quantity, $sku) => ['sku' => $sku, 'quantity' => $quantity])->values()->all()])
        ->assertOk();
}

function goLiveNow(object $test): void
{
    ($test->api)()->putJson('/api/communications/settings', [
        'enabled' => true, 'test_mode' => false, 'weekly_frequency_cap' => 3,
        'gateway' => ['endpoint' => 'https://relay.example.com/send', 'token' => 'secret-token'],
    ])->assertOk();
}

function reminders(object $test): Collection
{
    return asTenant($test->tenant, fn () => CommunicationMessage::query()->orderBy('id')->get());
}

it('never sends a reminder for a product that is out of stock', function () {
    Http::fake(['relay.example.com/*' => Http::response(['message_id' => 'wa-1'])]);
    repurchaseSettings($this, ['out_of_stock_action' => 'postpone']);
    stock($this, ['CROQ-A' => 0, 'CROQ-B' => 10]);
    goLiveNow($this);

    ($this->api)()->postJson('/api/communications/dispatch-due')->assertOk()->assertJsonPath('data.queued', 0);
    Http::assertNothingSent();
    $message = reminders($this)->first();
    expect($message->status)->toBe('postponed')->and($message->metadata['stock_reason'])->toBe('out_of_stock');

    // Still waiting: a second run the same day does nothing.
    ($this->api)()->postJson('/api/communications/dispatch-due')->assertJsonPath('data.queued', 0);

    // Stock arrives; after the postponement the reminder goes out once.
    stock($this, ['CROQ-A' => 5]);
    Carbon::setTestNow('2026-12-03 13:00:00');
    ($this->api)()->postJson('/api/communications/dispatch-due')->assertJsonPath('data.queued', 1);
    Http::assertSentCount(1);
    expect(reminders($this)->first()->status)->toBe('sent');
});

it('checks stock again right before sending and gives up after the longest postponement', function () {
    Http::fake();
    repurchaseSettings($this, ['out_of_stock_action' => 'postpone']);
    stock($this, ['CROQ-A' => 0]);
    goLiveNow($this);

    foreach (['2026-12-01', '2026-12-03 13:00', '2026-12-05 14:00', '2026-12-07 15:00'] as $day) {
        Carbon::setTestNow($day);
        ($this->api)()->postJson('/api/communications/dispatch-due')->assertOk();
    }
    Http::assertNothingSent();
    expect(reminders($this)->first()->status)->toBe('suppressed')->and(reminders($this)->first()->suppression_reason)->toBe('out_of_stock');
});

it('offers an available substitute with a cart link to the right product', function () {
    Http::fake(['relay.example.com/*' => Http::response(['message_id' => 'wa-1'])]);
    repurchaseSettings($this);
    stock($this, ['CROQ-A' => 0, 'CROQ-B' => 7]);
    ($this->api)()->postJson('/api/price-lists', ['key' => 'base', 'name' => 'Lista base', 'currency' => 'COP', 'items' => [
        ['product_id' => $this->products['CROQ-B'], 'unit_price' => 95000],
    ]])->assertSuccessful();
    goLiveNow($this);

    ($this->api)()->postJson('/api/communications/dispatch-due')->assertJsonPath('data.queued', 1);

    $link = asTenant($this->tenant, fn () => RepurchaseLink::query()->sole());
    expect($link->target_url)->toBe('https://tienda.example.com/cart/add?items=CROQ-B:2')
        ->and($link->items[0]['product_id'])->toBe($this->products['CROQ-B']);
    Http::assertSent(fn (HttpRequest $request) => str_starts_with($request['body'], 'Hola Ana, es hora de Croquetas B 8 kg a $')
        && str_contains($request['body'], '95.000')
        && str_ends_with($request['body'], "/r/pets/{$link->token}"));

    // The short link counts the click and opens the cart.
    $this->get("/r/pets/{$link->token}")->assertRedirect('https://tienda.example.com/cart/add?items=CROQ-B:2');
    expect(asTenant($this->tenant, fn () => $link->fresh()->clicks))->toBe(1);
    // An unknown token goes to the store home.
    $this->get('/r/pets/'.str_repeat('x', 24))->assertRedirect('https://tienda.example.com');
});

it('postpones when the live connector does not answer and reads stock and prices from it', function () {
    ($this->api)()->putJson('/api/integrations/connector', [
        'provider' => 'http', 'status' => 'active', 'endpoint' => 'https://erp-relay.example.com/crm', 'token' => 'erp-token', 'product_key' => 'sku', 'supports_reservations' => true,
    ])->assertOk()->assertJsonPath('data.token_configured', true)->assertJsonMissing(['token' => 'erp-token']);
    repurchaseSettings($this, ['out_of_stock_action' => 'postpone']);

    $down = true;
    Http::fake(['erp-relay.example.com/*' => function (HttpRequest $request) use (&$down) {
        return match (true) {
            $down => Http::response('down', 503),
            str_ends_with($request->url(), '/availability') => Http::response(['data' => [['key' => 'CROQ-A', 'quantity' => 12]]]),
            str_ends_with($request->url(), '/prices') => Http::response(['data' => [['key' => 'CROQ-A', 'price' => 81000, 'list_price' => 90000, 'promotion' => 'Semana mascotera']]]),
            default => Http::response(['reservation_id' => 'RES-77']),
        };
    }]);
    ($this->api)()->postJson('/api/communications/dispatch-due');
    expect(reminders($this)->first()->status)->toBe('postponed')->and(reminders($this)->first()->metadata['stock_reason'])->toBe('stock_unknown');

    $down = false;
    ($this->api)()->postJson('/api/integrations/connector/test', ['key' => 'CROQ-A'])->assertOk()
        ->assertJsonPath('data.ok', true)->assertJsonPath('data.quantity', 12)->assertJsonPath('data.promotion', 'Semana mascotera');
    Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer erp-token') && $request['keys'] === ['CROQ-A']);

    ($this->api)()->postJson("/api/accounts/{$this->account}/reservations", ['product_id' => $this->products['CROQ-A'], 'quantity' => 2])
        ->assertCreated()->assertJsonPath('data.external_reference', 'RES-77');
});

it('reserves only when the source system allows it', function () {
    ($this->api)()->postJson("/api/accounts/{$this->account}/reservations", ['product_id' => $this->products['CROQ-A'], 'quantity' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('product_id');
    ($this->api)()->getJson('/api/repurchase/settings')->assertOk()->assertJsonPath('data.reservations_supported', false);
});

it('renders prices, promotions and delivery conditions from the price lists', function () {
    Http::fake(['relay.example.com/*' => Http::response(['message_id' => 'wa-1'])]);
    repurchaseSettings($this, ['stock_check' => false, 'delivery_by_zone' => ['Norte' => 'Domicilio gratis en el norte']]);
    ($this->api)()->patchJson("/api/accounts/{$this->account}", ['zone' => 'Norte'])->assertOk();
    ($this->api)()->postJson('/api/price-lists', ['key' => 'base', 'name' => 'Lista base', 'currency' => 'COP', 'items' => [['product_id' => $this->products['CROQ-A'], 'unit_price' => 100000]]])->assertSuccessful();
    ($this->api)()->postJson('/api/price-lists', ['key' => 'promo', 'name' => 'Black Friday', 'currency' => 'COP', 'ends_at' => '2026-12-31', 'items' => [['product_id' => $this->products['CROQ-A'], 'unit_price' => 85000]]])->assertSuccessful();
    $template = ($this->api)()->postJson('/api/communications/templates', [
        'key' => 'precio', 'name' => 'Precio', 'channel' => 'whatsapp',
        'body' => '{{ product.name }}: {{ product.price }} (antes {{ product.list_price }}, {{ product.promotion }}). {{ delivery.conditions }}',
    ])->assertCreated()->json('data.id');
    ($this->api)()->patchJson('/api/communications/journeys/'.($this->api)()->getJson('/api/communications/journeys')->json('data.0.id'), ['template_id' => $template])->assertOk();
    goLiveNow($this);

    ($this->api)()->postJson('/api/communications/dispatch-due')->assertJsonPath('data.queued', 1);
    Http::assertSent(fn (HttpRequest $request) => preg_match('/^Croquetas A 8 kg: \$\s?85\.000 \(antes \$\s?100\.000, Black Friday\)\. Domicilio gratis en el norte$/u', $request['body']) === 1);
});

it('opens and resolves out-of-stock alerts with the expected demand', function () {
    Http::fake(['hooks.example.com/*' => Http::response('ok')]);
    repurchaseSettings($this);
    $hook = ($this->api)()->postJson('/api/webhook-endpoints', ['url' => 'https://hooks.example.com/crm', 'events' => ['stock.alert_opened', 'stock.alert_resolved']])
        ->assertCreated()->json();
    stock($this, ['CROQ-A' => 0]);

    ($this->api)()->postJson('/api/stock-alerts/refresh')->assertOk()->assertJsonPath('data.opened', 1);
    ($this->api)()->postJson('/api/stock-alerts/refresh')->assertOk()->assertJsonPath('data.opened', 0)->assertJsonPath('data.open', 1);
    ($this->api)()->getJson('/api/stock-alerts')->assertOk()
        ->assertJsonPath('data.0.product.sku', 'CROQ-A')->assertJsonPath('data.0.demand_accounts', 1)->assertJsonPath('data.0.demand_units', 2);

    stock($this, ['CROQ-A' => 4]);
    ($this->api)()->postJson('/api/stock-alerts/refresh')->assertJsonPath('data.resolved', 1)->assertJsonPath('data.open', 0);

    // Each event arrived signed with the endpoint's secret.
    Http::assertSentCount(2);
    Http::assertSent(function (HttpRequest $request) use ($hook) {
        $signature = 'sha256='.hash_hmac('sha256', $request->header('X-Webhook-Timestamp')[0].'.'.$request->body(), $hook['secret']);

        return $request->header('X-Webhook-Signature')[0] === $signature && $request['event'] === 'stock.alert_opened'
            && $request['data']['product']['sku'] === 'CROQ-A' && $request['tenant'] === 'pets';
    });
});

it('emails new out-of-stock alerts to the configured recipients, once', function () {
    Mail::fake();
    repurchaseSettings($this, ['alert_emails' => [' Compras@Example.com ', 'compras@example.com', 'bodega@example.com']]);
    ($this->api)()->getJson('/api/repurchase/settings')->assertJsonPath('data.alert_emails', ['compras@example.com', 'bodega@example.com']);
    stock($this, ['CROQ-A' => 0]);

    ($this->api)()->postJson('/api/stock-alerts/refresh')->assertJsonPath('data.opened', 1);
    ($this->api)()->postJson('/api/stock-alerts/refresh')->assertJsonPath('data.opened', 0);

    Mail::assertSent(StockAlertsMail::class, 1);
    Mail::assertSent(StockAlertsMail::class, function (StockAlertsMail $mail) {
        $html = $mail->render();

        return $mail->hasTo('compras@example.com') && $mail->hasTo('bodega@example.com')
            && $mail->alerts[0]['name'] === 'Croquetas A 8 kg' && $mail->alerts[0]['accounts'] === 1 && $mail->alerts[0]['units'] === '2'
            && str_contains($html, 'Croquetas A 8 kg') && str_contains($html, 'Grupo: adulto-8kg')
            && $mail->envelope()->subject === '1 producto agotado con clientes por recomprar · '.$this->tenant->name;
    });
});

it('keeps out-of-stock alerts on screen only without recipients and rejects bad emails', function () {
    Mail::fake();
    repurchaseSettings($this);
    stock($this, ['CROQ-A' => 0]);
    ($this->api)()->postJson('/api/stock-alerts/refresh')->assertJsonPath('data.opened', 1);
    Mail::assertNothingSent();

    ($this->api)()->putJson('/api/repurchase/settings', [
        ...($this->api)()->getJson('/api/repurchase/settings')->json('data'), 'alert_emails' => ['no-es-correo'],
    ])->assertUnprocessable()->assertJsonPath('errors', fn (array $errors) => str_contains(json_encode($errors, JSON_UNESCAPED_UNICODE), 'no-es-correo no es válido'));
});

it('retries failing webhooks, turns the endpoint off after too many failures and refuses internal URLs', function () {
    Http::fake(['hooks.example.com/*' => Http::response('nope', 500)]);
    ($this->api)()->postJson('/api/webhook-endpoints', ['url' => 'https://127.0.0.1/hook', 'events' => ['*']])->assertUnprocessable()->assertJsonValidationErrors('url');
    ($this->api)()->postJson('/api/webhook-endpoints', ['url' => 'http://hooks.example.com/hook', 'events' => ['*']])->assertUnprocessable();
    $endpoint = ($this->api)()->postJson('/api/webhook-endpoints', ['url' => 'https://hooks.example.com/hook', 'events' => ['*']])->assertCreated()->json('data.id');

    ($this->api)()->postJson("/api/webhook-endpoints/{$endpoint}/test")->assertOk();
    $delivery = asTenant($this->tenant, fn () => WebhookDelivery::query()->sole());
    expect($delivery->status)->toBe('failed')->and($delivery->attempts)->toBe(5)->and($delivery->response_status)->toBe(500);
    ($this->api)()->getJson("/api/webhook-endpoints/{$endpoint}/deliveries")->assertOk()->assertJsonPath('data.0.event', 'ping');

    asTenant($this->tenant, fn () => WebhookEndpoint::query()->update(['consecutive_failures' => 19]));
    ($this->api)()->postJson("/api/webhook-endpoints/{$endpoint}/test")->assertOk();
    ($this->api)()->getJson('/api/webhook-endpoints')->assertJsonPath('data.0.is_active', false);
});

it('suggests cross-sell products and ranks the next best actions', function () {
    repurchaseSettings($this, ['stock_check' => false]);
    ($this->api)()->postJson('/api/cross-sell-rules', ['name' => 'Alimento → snacks', 'if_category' => 'Alimento', 'suggest_category' => 'Snacks', 'priority' => 5])->assertCreated();
    ($this->api)()->postJson('/api/insights/recalculate')->assertSuccessful();

    $result = ($this->api)()->getJson("/api/accounts/{$this->account}/next-best-actions")->assertOk()->json();
    expect($result['cross_sell'][0]['name'])->toBe('Snack dental')
        ->and(collect($result['data'])->pluck('key')->all())->toContain('overdue_repurchase', 'cross_sell')
        ->and($result['data'][0]['key'])->toBe('overdue_repurchase')
        ->and($result['data'][0]['product'])->toBe('Croquetas A 8 kg');

    // Rules are configurable: turning one off removes its action.
    $rules = ($this->api)()->getJson('/api/next-best-action/rules')->json('data');
    $rules = array_map(fn ($rule) => [...$rule, 'enabled' => $rule['key'] !== 'overdue_repurchase'], $rules);
    ($this->api)()->putJson('/api/next-best-action/rules', ['rules' => $rules])->assertOk();
    expect(collect(($this->api)()->getJson("/api/accounts/{$this->account}/next-best-actions")->json('data'))->pluck('key'))->not->toContain('overdue_repurchase');
});

it('serves the public API with scoped keys, inside the key tenant only', function () {
    $other = createTenant(['slug' => 'otra', 'plan' => 'growth']);
    actingInTenant(ownerOf($other), $other)->postJson('/api/accounts', ['type' => 'person', 'name' => 'Cliente ajeno'])->assertCreated();

    $read = ($this->api)()->postJson('/api/api-keys', ['name' => 'BI', 'abilities' => ['read']])->assertCreated()->json('plain_key');
    $write = ($this->api)()->postJson('/api/api-keys', ['name' => 'eSuite', 'abilities' => ['write']])->assertCreated()->json('plain_key');
    ($this->api)()->getJson('/api/api-keys')->assertOk()->assertDontSee($read)->assertJsonCount(2, 'data');

    $this->withToken($read)->getJson('/api/v1/accounts')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Ana Pérez');
    $this->withToken($read)->getJson('/api/v1/accounts?document_number=123')->assertOk()->assertJsonCount(1, 'data');
    $this->withToken($read)->postJson('/api/v1/inventory/sync', ['source' => 'esuite', 'items' => [['sku' => 'CROQ-A', 'quantity' => 3]]])->assertForbidden();
    $this->withToken($write)->postJson('/api/v1/inventory/sync', ['source' => 'esuite', 'items' => [['sku' => 'CROQ-A', 'quantity' => 3], ['sku' => 'NOPE', 'quantity' => 1]]])
        ->assertOk()->assertJsonPath('meta.updated', 1)->assertJsonPath('meta.unmatched', 1);
    $this->withToken($write)->getJson("/api/v1/accounts/{$this->account}/next-best-actions")->assertOk();

    $otherAccount = actingInTenant(ownerOf($other), $other)->getJson('/api/accounts')->json('data.0.id');
    $this->withToken($read)->getJson("/api/v1/accounts/{$otherAccount}")->assertNotFound();

    $keyId = collect(($this->api)()->getJson('/api/api-keys')->json('data'))->firstWhere('name', 'BI')['id'];
    ($this->api)()->deleteJson("/api/api-keys/{$keyId}")->assertNoContent();
    $this->withToken($read)->getJson('/api/v1/accounts')->assertUnauthorized();
    $this->withToken('crm_aaaaaaaaaa_'.str_repeat('a', 40))->getJson('/api/v1/accounts')->assertUnauthorized();
});

it('keeps integrations to administrators and repurchase to the B2C module', function () {
    $member = memberOf($this->tenant, Permissions::ROLE_MEMBER);
    actingInTenant($member, $this->tenant)->getJson('/api/stock-alerts')->assertOk();
    actingInTenant($member, $this->tenant)->getJson('/api/api-keys')->assertForbidden();
    actingInTenant($member, $this->tenant)->putJson('/api/integrations/connector', ['provider' => 'snapshot', 'status' => 'active', 'product_key' => 'sku'])->assertForbidden();
    actingInTenant($member, $this->tenant)->postJson('/api/cross-sell-rules', ['name' => 'x', 'if_category' => 'a', 'suggest_category' => 'b'])->assertForbidden();
    actingInTenant($member, $this->tenant)->postJson('/api/webhook-endpoints', ['url' => 'https://hooks.example.com', 'events' => ['*']])->assertForbidden();

    $starter = createTenant(['slug' => 'basico', 'plan' => 'starter']);
    actingInTenant(ownerOf($starter), $starter)->getJson('/api/stock-alerts')->assertNotFound();
    actingInTenant(ownerOf($starter), $starter)->getJson('/api/repurchase/settings')->assertNotFound();
    // The public API and webhooks are platform features, available on every plan.
    actingInTenant(ownerOf($starter), $starter)->getJson('/api/api-keys')->assertOk();
});

it('builds basket links for advisors', function () {
    repurchaseSettings($this, ['stock_check' => false]);
    ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => [[
        'external_id' => 'O-2', 'occurred_at' => '2026-11-28',
        'customer' => ['name' => 'Ana Pérez', 'document_number' => '123'],
        'items' => [['product_external_id' => 'P1', 'quantity' => 1, 'unit_price' => 100000], ['product_external_id' => 'P3', 'quantity' => 3, 'unit_price' => 9000]],
    ]]])->assertOk();

    ($this->api)()->postJson("/api/accounts/{$this->account}/repurchase-links", ['mode' => 'basket'])->assertCreated()
        ->assertJsonPath('data.target_url', 'https://tienda.example.com/cart/add?items=CROQ-A:1,SNACK-1:3');

    // With the stock check on, a basket product that ran out goes in as its substitute.
    repurchaseSettings($this);
    stock($this, ['CROQ-A' => 0, 'CROQ-B' => 5, 'SNACK-1' => 9]);
    ($this->api)()->postJson("/api/accounts/{$this->account}/repurchase-links", ['mode' => 'basket'])->assertCreated()
        ->assertJsonPath('data.target_url', 'https://tienda.example.com/cart/add?items=CROQ-B:1,SNACK-1:3');
    ($this->api)()->getJson("/api/accounts/{$this->account}/repurchase-links")->assertOk()->assertJsonCount(2, 'data');
});
