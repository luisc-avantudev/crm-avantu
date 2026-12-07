<?php

use App\Domain\Accounts\Models\Order;
use App\Domain\Sales\Actions\GenerateRepurchaseOpportunities;
use App\Domain\Sales\Mail\QuoteMail;
use App\Domain\Sales\Models\Lead;
use App\Domain\Sales\Models\Opportunity;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

/*
| Phase 8: a B2B tenant takes a lead to an accepted quote and an order, and
| sees its forecast for the month.
*/
beforeEach(function () {
    Carbon::setTestNow('2027-03-10 15:00:00');
    $this->tenant = createTenant(['slug' => 'distri', 'plan' => 'enterprise', 'timezone' => 'America/Bogota', 'currency' => 'COP', 'locale' => 'es-CO']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);

    ($this->api)()->postJson('/api/integrations/products/sync', ['source' => 'erp', 'products' => [
        ['external_id' => 'P1', 'sku' => 'GUANTE-01', 'name' => 'Guantes de nitrilo', 'presentation' => 'Caja x 100', 'category' => 'Protección'],
        ['external_id' => 'P2', 'sku' => 'CASCO-01', 'name' => 'Casco de seguridad', 'category' => 'Protección'],
    ]])->assertOk();
    $products = ($this->api)()->getJson('/api/products')->json('data');
    $this->products = collect($products)->pluck('id', 'sku')->all();
    $this->priceList = ($this->api)()->postJson('/api/price-lists', ['key' => 'mayorista', 'name' => 'Mayorista', 'currency' => 'COP', 'items' => [
        ['product_id' => $this->products['GUANTE-01'], 'unit_price' => 50000],
        ['product_id' => $this->products['CASCO-01'], 'unit_price' => 80000],
    ]])->assertSuccessful()->json('data.id');
});

function salesSettings(object $test, array $changes = []): void
{
    ($test->api)()->putJson('/api/sales/settings', [...[
        'repurchase_opportunities' => true, 'grace_days' => 7, 'max_days_overdue' => 120, 'close_in_days' => 30,
        'quote_prefix' => 'COT-', 'quote_validity_days' => 30, 'default_tax_percent' => 19, 'quote_terms' => 'Pago a 30 días.',
        'order_destination' => 'crm', 'lead_form_enabled' => false,
    ], ...$changes])->assertOk();
}

it('creates a default pipeline and validates stage changes', function () {
    $pipeline = ($this->api)()->getJson('/api/sales/pipelines')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_default', true)->assertJsonCount(6, 'data.0.stages')->json('data.0');

    $stages = collect($pipeline['stages'])->map(fn ($stage) => collect($stage)->only(['id', 'name', 'kind', 'probability'])->all());
    ($this->api)()->patchJson("/api/sales/pipelines/{$pipeline['id']}", ['stages' => $stages->where('kind', 'open')->values()->all()])
        ->assertUnprocessable()->assertJsonValidationErrors('stages');

    // Rename, drop "Calificación" and add "Demostración" before "Ganada".
    $next = $stages->reject(fn ($stage) => $stage['name'] === 'Calificación')->values()->all();
    array_splice($next, 3, 0, [['name' => 'Demostración', 'kind' => 'open', 'probability' => 60]]);
    ($this->api)()->patchJson("/api/sales/pipelines/{$pipeline['id']}", ['name' => 'Ventas corporativas', 'stages' => $next])->assertOk()
        ->assertJsonPath('data.name', 'Ventas corporativas')->assertJsonCount(6, 'data.stages')->assertJsonPath('data.stages.3.name', 'Demostración');

    // A stage in use cannot be deleted.
    $account = ($this->api)()->postJson('/api/accounts', ['type' => 'organization', 'name' => 'Constructora Andes'])->json('data.id');
    ($this->api)()->postJson('/api/sales/opportunities', ['name' => 'Dotación', 'account_id' => $account])->assertCreated();
    $without = collect($next)->reject(fn ($stage) => ($stage['name'] ?? '') === 'Prospección')->values()->all();
    ($this->api)()->patchJson("/api/sales/pipelines/{$pipeline['id']}", ['stages' => $without])->assertUnprocessable()->assertJsonValidationErrors('stages');
});

it('takes a lead to an accepted quote, an order and the forecast', function () {
    Mail::fake();
    salesSettings($this);

    // Lead → account (organization), contact and opportunity.
    $lead = ($this->api)()->postJson('/api/sales/leads', [
        'name' => 'Laura Gómez', 'company' => 'Constructora Andes', 'email' => 'laura@andes.example.com', 'phone' => '+57 300 111 2233',
        'job_title' => 'Compras', 'document_type' => 'nit', 'document_number' => '900.123.456-7', 'estimated_value' => 3000000,
    ])->assertCreated()->assertJsonPath('data.status', 'new')->assertJsonPath('data.source', 'manual')->json('data.id');
    $converted = ($this->api)()->postJson("/api/sales/leads/{$lead}/convert", ['expected_close_date' => '2027-03-25'])->assertOk()
        ->assertJsonPath('data.status', 'converted')->assertJsonPath('data.account.name', 'Constructora Andes')->json('data');
    ($this->api)()->postJson("/api/sales/leads/{$lead}/convert")->assertUnprocessable();
    $account = ($this->api)()->getJson("/api/accounts/{$converted['account']['id']}")->assertOk()
        ->assertJsonPath('data.type', 'organization')->assertJsonPath('data.document_number', '9001234567')->json('data');
    $contact = ($this->api)()->getJson("/api/accounts/{$account['id']}/contacts")->assertJsonPath('data.0.first_name', 'Laura')->json('data.0.id');

    $opportunity = ($this->api)()->getJson("/api/sales/opportunities/{$converted['opportunity_id']}")->assertOk()
        ->assertJsonPath('data.amount', 3000000)->assertJsonPath('data.stage.name', 'Prospección')->assertJsonPath('data.source', 'lead')
        ->assertJsonPath('data.contact.id', $contact)->assertJsonPath('data.owner.id', $this->owner->id)->json('data');
    $stages = collect(($this->api)()->getJson('/api/sales/pipelines')->json('data.0.stages'))->keyBy('name');
    ($this->api)()->postJson("/api/sales/opportunities/{$opportunity['id']}/move", ['stage_id' => $stages['Propuesta']['id']])->assertOk()
        ->assertJsonPath('data.status', 'open')->assertJsonPath('data.weighted_amount', 1500000);

    // Quote: list price, 10 % discount on gloves, 19 % default tax.
    $quote = ($this->api)()->postJson('/api/sales/quotes', [
        'opportunity_id' => $opportunity['id'], 'price_list_id' => $this->priceList, 'items' => [
            ['product_id' => $this->products['GUANTE-01'], 'quantity' => 40, 'discount_percent' => 10],
            ['product_id' => $this->products['CASCO-01'], 'quantity' => 10],
            ['description' => 'Transporte', 'quantity' => 1, 'unit_price' => 120000, 'tax_percent' => 0],
        ],
    ])->assertCreated()->assertJsonPath('data.number', 'COT-000001')->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.account.id', $account['id'])->assertJsonPath('data.contact.id', $contact)
        ->assertJsonPath('data.valid_until', '2027-04-09')->assertJsonPath('data.terms', 'Pago a 30 días.')
        ->assertJsonPath('data.items.0.description', 'Guantes de nitrilo Caja x 100')->assertJsonPath('data.items.0.unit_price', 50000)
        // 40 × 50.000 = 2.000.000 − 10 % = 1.800.000 + 19 % = 2.142.000; 10 × 80.000 = 800.000 + 19 % = 952.000; transport 120.000.
        ->assertJsonPath('data.items.0.total', 2142000)->assertJsonPath('data.subtotal', 2920000)->assertJsonPath('data.discount_total', 200000)
        ->assertJsonPath('data.tax_total', 494000)->assertJsonPath('data.total', 3214000)->json('data');
    expect(($this->api)()->postJson('/api/sales/quotes', ['account_id' => $account['id'], 'items' => [['description' => 'Otro', 'quantity' => 1, 'unit_price' => 1]]])->json('data.number'))->toBe('COT-000002');

    $pdf = ($this->api)()->get("/api/sales/quotes/{$quote['id']}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($pdf->getContent())->toStartWith('%PDF-1.4')->toEndWith("%%EOF\n");

    ($this->api)()->postJson("/api/sales/quotes/{$quote['id']}/send", ['message' => 'Adjuntamos la propuesta.'])->assertOk()
        ->assertJsonPath('data.status', 'sent')->assertJsonPath('data.sent_to', 'laura@andes.example.com');
    Mail::assertSent(QuoteMail::class, fn (QuoteMail $mail) => $mail->hasTo('laura@andes.example.com') && $mail->number === 'COT-000001' && str_starts_with($mail->pdf, '%PDF'));
    ($this->api)()->patchJson("/api/sales/quotes/{$quote['id']}", ['notes' => 'Cambio'])->assertUnprocessable();

    // Accepted → an order in the CRM and the opportunity won with the quote total.
    $accepted = ($this->api)()->postJson("/api/sales/quotes/{$quote['id']}/accept")->assertOk()->assertJsonPath('data.status', 'accepted')->json('data');
    asTenant($this->tenant, function () use ($accepted, $account) {
        $order = Order::query()->with('items')->findOrFail($accepted['order_id']);
        expect($order->source)->toBe('quote')->and($order->external_id)->toBe('COT-000001')->and($order->account_id)->toBe($account['id'])
            ->and($order->status)->toBe('completed')->and((float) $order->total)->toBe(3214000.0)->and($order->items)->toHaveCount(3);
    });
    ($this->api)()->getJson("/api/sales/opportunities/{$opportunity['id']}")->assertJsonPath('data.status', 'won')
        ->assertJsonPath('data.amount', 3214000)->assertJsonPath('data.stage.name', 'Ganada')->assertJsonPath('data.quotes.0.status', 'accepted');
    ($this->api)()->postJson("/api/sales/quotes/{$quote['id']}/accept")->assertUnprocessable();

    // Another open opportunity expected this month, another one lost (reason required).
    $second = ($this->api)()->postJson('/api/sales/opportunities', [
        'name' => 'Renovación cascos', 'account_id' => $account['id'], 'amount' => 2000000, 'expected_close_date' => '2027-03-28', 'stage_id' => $stages['Negociación']['id'],
    ])->assertCreated()->json('data.id');
    $third = ($this->api)()->postJson('/api/sales/opportunities', ['name' => 'Botas', 'account_id' => $account['id'], 'amount' => 900000])->json('data.id');
    ($this->api)()->postJson("/api/sales/opportunities/{$third}/move", ['stage_id' => $stages['Perdida']['id']])->assertUnprocessable()->assertJsonValidationErrors('lost_reason');
    ($this->api)()->postJson("/api/sales/opportunities/{$third}/move", ['stage_id' => $stages['Perdida']['id'], 'lost_reason' => 'Precio'])->assertOk()->assertJsonPath('data.status', 'lost');

    $report = ($this->api)()->getJson('/api/sales/reports?from=2027-03-01&to=2027-03-31&month=2027-03')->assertOk()->json('data');
    expect($report['summary']['won_count'])->toBe(1)
        ->and($report['summary']['lost_count'])->toBe(1)
        ->and($report['summary']['win_rate'])->toEqual(0.5)
        ->and($report['forecast']['won'])->toEqual(3214000)
        ->and($report['forecast']['weighted'])->toEqual(1500000) // 2.000.000 × 75 %
        ->and($report['forecast']['expected'])->toEqual(4714000)
        ->and($report['by_owner'][0]['owner'])->toBe($this->owner->name)
        ->and($report['lost_reasons'][0])->toMatchArray(['reason' => 'Precio', 'count' => 1])
        ->and($report['leads'])->toMatchArray(['created' => 1, 'converted' => 1])
        ->and(collect($report['funnel'])->firstWhere('name', 'Negociación')['count'])->toBe(1);

    // The timeline tells the story.
    $titles = collect(($this->api)()->getJson("/api/accounts/{$account['id']}/activities")->json('data'))->pluck('title');
    expect($titles)->toContain('Lead convertido: Laura Gómez', 'Cotización COT-000001 enviada a laura@andes.example.com', 'Cotización COT-000001 aceptada');
    expect($second)->toBeInt();
});

it('captures leads from the web form, the public API and a file', function () {
    $this->postJson('/api/forms/leads/distri', ['name' => 'Pedro', 'email' => 'pedro@example.com'])->assertNotFound();
    salesSettings($this, ['lead_form_enabled' => true]);
    $settings = ($this->api)()->getJson('/api/sales/settings')->assertOk()->json('data');
    expect($settings['lead_form_token'])->toStartWith('lf_')->and($settings['lead_form_url'])->toEndWith('/api/forms/leads/distri');

    $this->postJson('/api/forms/leads/distri', ['name' => 'Pedro', 'email' => 'pedro@example.com'], ['X-Form-Token' => 'wrong'])->assertNotFound();
    $this->postJson('/api/forms/leads/distri', ['name' => 'Pedro', 'company' => 'Ferretería Sur', 'email' => 'Pedro@Example.com', 'token' => $settings['lead_form_token']])->assertAccepted();
    $this->postJson('/api/forms/leads/distri', ['name' => 'Bot', 'email' => 'bot@example.com', 'website' => 'http://spam'], ['X-Form-Token' => $settings['lead_form_token']])->assertAccepted();
    $this->postJson('/api/forms/leads/distri', ['name' => 'Sin datos'], ['X-Form-Token' => $settings['lead_form_token']])->assertUnprocessable();

    // A member without settings.manage does not see the token.
    actingInTenant(memberOf($this->tenant), $this->tenant)->getJson('/api/sales/settings')->assertOk()->assertJsonPath('data.lead_form_token', null);

    $key = ($this->api)()->postJson('/api/api-keys', ['name' => 'Landing', 'abilities' => ['write']])->json('plain_key');
    $this->withToken($key)->postJson('/api/v1/leads', ['name' => 'Marta', 'company' => 'Taller Norte', 'phone' => '3001112233', 'external_id' => 'HUB-9'])->assertCreated();
    $this->withToken($key)->postJson('/api/v1/leads', ['name' => 'Marta Ruiz', 'company' => 'Taller Norte', 'phone' => '3001112233', 'external_id' => 'HUB-9'])->assertOk()->assertJsonPath('data.name', 'Marta Ruiz');

    $csv = "Nombre;Empresa;Correo;Teléfono;Valor estimado;Notas\nAna Ríos;Metalmecánica Ríos;ana@rios.example.com;3104445566;1.500.000;Feria\n;;;;;\nSin correo;;no-es-email;;;\n";
    ($this->api)()->post('/api/sales/leads/import', ['file' => UploadedFile::fake()->createWithContent('leads.csv', $csv)])->assertOk()
        ->assertJsonPath('data.created', 1)->assertJsonPath('data.skipped', 1)->assertJsonPath('data.columns.estimated_value', 'Valor estimado');

    $leads = collect(($this->api)()->getJson('/api/sales/leads')->assertOk()->json('data'))->keyBy('name');
    expect($leads->keys()->sort()->values()->all())->toBe(['Ana Ríos', 'Marta Ruiz', 'Pedro'])
        ->and($leads['Pedro']['source'])->toBe('form')->and($leads['Pedro']['email'])->toBe('pedro@example.com')
        ->and($leads['Marta Ruiz']['source'])->toBe('api')
        ->and($leads['Ana Ríos'])->toMatchArray(['source' => 'import', 'estimated_value' => 1500000, 'source_detail' => 'leads.csv']);

    ($this->api)()->patchJson("/api/sales/leads/{$leads['Pedro']['id']}", ['status' => 'disqualified'])->assertUnprocessable()->assertJsonValidationErrors('disqualified_reason');
    ($this->api)()->patchJson("/api/sales/leads/{$leads['Pedro']['id']}", ['status' => 'disqualified', 'disqualified_reason' => 'Sin presupuesto'])->assertOk();
    ($this->api)()->getJson('/api/sales/leads?status=active')->assertJsonCount(2, 'data');
});

it('opens opportunities for organizations with an overdue repurchase, once per cycle', function () {
    $order = fn (string $id, string $date, array $customer) => ['external_id' => $id, 'occurred_at' => $date, 'customer' => $customer, 'items' => [
        ['product_external_id' => 'P1', 'sku' => 'GUANTE-01', 'product_name' => 'Guantes de nitrilo', 'quantity' => 20, 'unit_price' => 48000, 'cycle_days' => 30],
    ]];
    $company = ['name' => 'Clínica Central', 'type' => 'organization', 'document_number' => '800111222'];
    $person = ['name' => 'Juan Pérez', 'document_number' => '1010'];
    ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'erp', 'orders' => [
        $order('A1', '2026-11-01 10:00', $company), $order('A2', '2026-12-01 10:00', $company), $order('A3', '2027-01-01 10:00', $company),
        $order('B1', '2026-11-01 10:00', $person), $order('B2', '2026-12-01 10:00', $person), $order('B3', '2027-01-01 10:00', $person),
    ]])->assertOk();
    ($this->api)()->postJson('/api/insights/recalculate')->assertSuccessful();

    ($this->api)()->postJson('/api/sales/opportunities/generate')->assertOk()->assertJsonPath('data.created', 1);
    ($this->api)()->postJson('/api/sales/opportunities/generate')->assertOk()->assertJsonPath('data.created', 0);
    $board = ($this->api)()->getJson('/api/sales/opportunities')->assertOk()->assertJsonCount(1, 'data')->json('data.0');
    expect($board)->toMatchArray(['name' => 'Recompra: Guantes de nitrilo', 'source' => 'repurchase', 'amount' => 960000, 'expected_close_date' => '2027-04-09'])
        ->and($board['account']['name'])->toBe('Clínica Central');

    salesSettings($this, ['repurchase_opportunities' => false]);
    asTenant($this->tenant, fn () => Opportunity::query()->delete());
    expect(asTenant($this->tenant->refresh(), fn () => app(GenerateRepurchaseOpportunities::class)->handle()))->toBe(0);
});

it('sends accepted quotes to the ERP and reads credit terms through the connector', function () {
    $account = ($this->api)()->postJson('/api/accounts', ['type' => 'organization', 'name' => 'Hospital Norte', 'document_type' => 'nit', 'document_number' => '890900'])->json('data.id');
    ($this->api)()->getJson("/api/accounts/{$account}/credit")->assertOk()->assertJsonPath('data.supported', false);

    ($this->api)()->putJson('/api/integrations/connector', [
        'provider' => 'http', 'status' => 'active', 'endpoint' => 'https://erp-relay.example.com/crm', 'token' => 'erp-token', 'product_key' => 'sku',
        'supports_orders' => true, 'supports_credit' => true,
    ])->assertOk()->assertJsonPath('data.supports_orders', true)->assertJsonPath('data.supports_credit', true);
    salesSettings($this, ['order_destination' => 'erp', 'default_tax_percent' => 0]);

    $sent = [];
    Http::fake(['erp-relay.example.com/*' => function (HttpRequest $request) use (&$sent) {
        $sent[] = $request;

        return match (true) {
            str_ends_with($request->url(), '/credit') => Http::response(['data' => ['limit' => 10000000, 'available' => 2500000, 'overdue' => 0, 'term_days' => 30, 'blocked' => false]]),
            str_ends_with($request->url(), '/prices') => Http::response(['data' => [['key' => 'CASCO-01', 'price' => 75000, 'list_price' => 78000]]]),
            default => Http::response(['order_id' => 'PV-5501']),
        };
    }]);

    ($this->api)()->getJson("/api/accounts/{$account}/credit")->assertOk()->assertJsonPath('data.available', true)
        ->assertJsonPath('data.credit.available', 2500000)->assertJsonPath('data.credit.term_days', 30);

    // Without a price list, the line takes the connector's list price.
    $quote = ($this->api)()->postJson('/api/sales/quotes', ['account_id' => $account, 'items' => [['product_id' => $this->products['CASCO-01'], 'quantity' => 5]]])
        ->assertCreated()->assertJsonPath('data.items.0.unit_price', 78000)->json('data.id');
    ($this->api)()->postJson("/api/sales/quotes/{$quote}/accept")->assertOk()->assertJsonPath('data.erp_reference', 'PV-5501')->assertJsonPath('data.order_id', null);

    $orderCall = collect($sent)->first(fn (HttpRequest $request) => str_ends_with($request->url(), '/orders'));
    expect($orderCall['number'])->toBe('COT-000001')->and($orderCall['account_ref'])->toBe('890900')
        ->and($orderCall['items'][0])->toMatchArray(['key' => 'CASCO-01', 'quantity' => 5, 'total' => 390000])
        ->and(asTenant($this->tenant, fn () => Order::query()->count()))->toBe(0);
});

it('keeps sales behind the b2b module and inside the tenant', function () {
    $account = ($this->api)()->postJson('/api/accounts', ['type' => 'organization', 'name' => 'Constructora Andes'])->json('data.id');
    $opportunity = ($this->api)()->postJson('/api/sales/opportunities', ['name' => 'Dotación', 'account_id' => $account, 'amount' => 1000])->json('data.id');
    $lead = ($this->api)()->postJson('/api/sales/leads', ['name' => 'Laura'])->json('data.id');

    $other = createTenant(['slug' => 'otra', 'plan' => 'enterprise']);
    $intruder = fn () => actingInTenant(ownerOf($other), $other);
    $intruder()->getJson("/api/sales/opportunities/{$opportunity}")->assertNotFound();
    $intruder()->postJson("/api/sales/leads/{$lead}/convert")->assertNotFound();
    $intruder()->postJson('/api/sales/opportunities', ['name' => 'Robo', 'account_id' => $account])->assertUnprocessable()->assertJsonValidationErrors('account_id');
    $intruder()->getJson('/api/sales/opportunities')->assertOk()->assertJsonCount(0, 'data');
    expect(asTenant($other, fn () => Lead::query()->count()))->toBe(0);

    $growth = createTenant(['slug' => 'retail', 'plan' => 'growth']);
    actingInTenant(ownerOf($growth), $growth)->getJson('/api/sales/opportunities')->assertNotFound();
    actingInTenant(ownerOf($growth), $growth)->postJson('/api/sales/leads', ['name' => 'X'])->assertNotFound();

    $member = memberOf($this->tenant);
    actingInTenant($member, $this->tenant)->getJson('/api/sales/opportunities')->assertOk();
    actingInTenant($member, $this->tenant)->postJson('/api/sales/leads', ['name' => 'X'])->assertForbidden();
});
