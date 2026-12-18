<?php

use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Communications\Actions\MaterializeDueJourneys;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Identity\Permissions;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 12:00:00');
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);

    ($this->api)()->postJson('/api/custom-objects', ['key' => 'mascota', 'label' => 'Mascota', 'plural_label' => 'Mascotas', 'fields' => [
        ['key' => 'nombre', 'label' => 'Nombre', 'type' => 'text'],
    ]])->assertCreated();
    $sync = fn (array $orders) => ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => $orders])->assertOk();
    $this->order = fn (string $id, string $date, array $extra = []) => [
        'external_id' => $id, 'occurred_at' => $date,
        'customer' => ['name' => 'Ana Pérez', 'document_number' => '1', 'email' => 'ana@example.com', 'phone' => '3001112233'],
        'items' => [['product_external_id' => 'P1', 'product_name' => 'Croquetas', 'presentation' => '8 kg', 'quantity' => 1, 'unit_price' => 100000, 'cycle_days' => 30, 'reminder_days' => 5, ...$extra]],
    ];
    $this->sync = $sync;
    // Next estimated purchase: 2026-11-30, reminder 2026-11-25.
    $sync([($this->order)('O-1', '2026-10-31')]);

    $this->account = ($this->api)()->getJson('/api/accounts')->json('data.0.id');
    $this->contact = ($this->api)()->postJson("/api/accounts/{$this->account}/contacts", ['first_name' => 'Ana', 'phone' => '3001112233', 'email' => 'ana@example.com', 'is_primary' => true])->json('data.id');
    $pet = ($this->api)()->postJson('/api/custom-objects/mascota/records', ['account_id' => $this->account, 'data' => ['nombre' => 'Toby']])->json('data.id');
    $this->pet = $pet;

    $this->template = ($this->api)()->postJson('/api/communications/templates', [
        'key' => 'reposicion', 'name' => 'Reposición', 'channel' => 'whatsapp',
        'body' => 'Hola {{ contact.first_name }}, a {{ object.mascota.nombre }} se le acaba {{ product.name }} ({{ product.presentation }}) el {{ purchase.next_date }}.',
    ])->assertCreated()->json('data.id');
    $this->journey = ($this->api)()->postJson('/api/communications/journeys', [
        'key' => 'reposicion', 'name' => 'Reposición', 'template_id' => $this->template, 'anchor' => 'reminder_at', 'offset_days' => 0, 'is_active' => true,
    ])->assertCreated()->assertJsonPath('data.channel', 'whatsapp')->json('data.id');
});

function grantConsent(object $test, string $channel = 'whatsapp'): void
{
    ($test->api)()->putJson("/api/accounts/{$test->account}/contacts/{$test->contact}/preferences", [
        'channel' => $channel, 'consent_status' => 'granted', 'consent_source' => 'Formulario web', 'legal_basis' => 'Autorización Ley 1581',
    ])->assertSuccessful();
}

function goLive(object $test, int $cap = 3): void
{
    ($test->api)()->putJson('/api/communications/settings', [
        'enabled' => true, 'test_mode' => false, 'weekly_frequency_cap' => $cap,
        'gateway' => ['endpoint' => 'https://relay.example.com/send', 'token' => 'secret-token', 'from' => 'Holanda'],
    ])->assertOk();
}

function messages(object $test): Collection
{
    return asTenant($test->tenant, fn () => CommunicationMessage::query()->orderBy('id')->get());
}

it('rejects unknown template variables and offers the tenant catalog', function () {
    ($this->api)()->postJson('/api/communications/templates', ['key' => 'x', 'name' => 'X', 'channel' => 'sms', 'body' => 'Hola {{ account.password }} {{ object.gato.nombre }}'])
        ->assertUnprocessable()->assertJsonValidationErrors('body');
    $keys = collect(($this->api)()->getJson('/api/communications/variables')->assertOk()->json('data'))->pluck('key');
    expect($keys)->toContain('object.mascota.nombre', 'product.presentation', 'purchase.next_date');
});

it('accepts the campaign short names as aliases of the catalog', function () {
    // {{nombre}} and {{producto_habitual}} are the same data as in campaigns.
    $id = ($this->api)()->postJson('/api/communications/templates', ['key' => 'corto', 'name' => 'Corto', 'channel' => 'sms',
        'body' => 'Hola {{nombre}}, tu {{producto_habitual}} llega el {{proxima_recompra}}.'])->assertCreated()->json('data.id');
    $journey = ($this->api)()->postJson('/api/communications/journeys', ['key' => 'corto', 'name' => 'Corto', 'template_id' => $id, 'anchor' => 'reminder_at', 'offset_days' => 0])
        ->assertCreated()->json('data.id');
    ($this->api)()->postJson("/api/communications/journeys/{$journey}/preview")->assertOk()
        ->assertJsonPath('data.body', fn (string $body) => str_starts_with($body, 'Hola Andrea, tu Producto de prueba llega el '));
    // {{mascota}} needs the mascotas module.
    ($this->api)()->postJson('/api/communications/templates', ['key' => 'pet', 'name' => 'Pet', 'channel' => 'sms', 'body' => 'Hola {{mascota}}'])
        ->assertUnprocessable()->assertJsonValidationErrors('body');

    $catalog = collect(($this->api)()->getJson('/api/communications/variables')->assertOk()->json('data'))->keyBy('key');
    expect($catalog['contact.first_name']['alias'])->toBe('nombre')
        ->and($catalog['purchase.last_date']['alias'])->toBe('ultima_compra')
        ->and($catalog['product.price']['alias'])->toBeNull()
        ->and($catalog->has('pet.name'))->toBeFalse();
});

it('only schedules messages for contacts with documented consent', function () {
    asTenant($this->tenant, fn () => app(MaterializeDueJourneys::class)->handle());
    expect(messages($this)->pluck('suppression_reason')->all())->toBe(['no_consented_contact']);

    grantConsent($this);
    asTenant($this->tenant, fn () => app(MaterializeDueJourneys::class)->handle());
    asTenant($this->tenant, fn () => app(MaterializeDueJourneys::class)->handle());
    // Test mode by default: simulated, never sent, and not duplicated.
    expect(messages($this)->where('contact_id', $this->contact)->pluck('status')->all())->toBe(['simulated']);
});

it('sends through the relay with the rendered template, once', function () {
    Http::fake(['relay.example.com/*' => Http::response(['message_id' => 'wa-1'])]);
    grantConsent($this);
    goLive($this);

    ($this->api)()->postJson('/api/communications/dispatch-due')->assertOk()->assertJsonPath('data.queued', 1);
    ($this->api)()->postJson('/api/communications/dispatch-due')->assertOk()->assertJsonPath('data.queued', 0);

    Http::assertSentCount(1);
    Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer secret-token')
        && $request['to'] === '3001112233'
        && $request['body'] === 'Hola Ana, a Toby se le acaba Croquetas (8 kg) el 30 de noviembre de 2026.');
    expect(messages($this)->first()->status)->toBe('sent')->and(messages($this)->first()->provider_message_id)->toBe('wa-1');
});

it('fills the short names in a journey message, {{mascota}} and {{mascotas}} included with the mascotas module', function () {
    Http::fake(['relay.example.com/*' => Http::response(['message_id' => 'wa-2'])]);
    Sanctum::actingAs(User::factory()->superadmin()->create());
    $this->patchJson("/api/admin/tenants/{$this->tenant->id}", ['features' => ['mascotas' => true]])->assertOk();
    // Each request starts with fresh module values; this test runs them in one process.
    Feature::flushCache();
    asTenant($this->tenant, function () {
        $toby = CustomRecord::query()->where('account_id', $this->account)->firstOrFail();
        $toby->update(['data' => ['nombre' => 'Toby', 'especie' => 'Perro']]);
        CustomRecord::query()->create(['object_type_id' => $toby->object_type_id, 'account_id' => $this->account, 'data' => ['nombre' => 'Mía', 'especie' => 'Gato']])
            ->forceFill(['created_at' => now()->addMinute(), 'updated_at' => now()->subDay()])->save();
    });
    ($this->api)()->patchJson("/api/communications/templates/{$this->template}", [
        'key' => 'reposicion', 'name' => 'Reposición', 'channel' => 'whatsapp',
        'body' => 'Hola {{nombre}}, a {{mascota}} se le acaba {{producto_habitual}} el {{proxima_recompra}}. Saludos a {{mascotas}}.',
    ])->assertOk();
    grantConsent($this);
    goLive($this);

    ($this->api)()->postJson('/api/communications/dispatch-due')->assertOk()->assertJsonPath('data.queued', 1);

    Http::assertSent(fn (HttpRequest $request) => $request['body'] === 'Hola Ana, a Toby se le acaba Croquetas el 30 de noviembre de 2026. Saludos a Toby y Mía.');
});

it('suppresses the reminder when the customer already bought', function () {
    Http::fake();
    grantConsent($this);
    ($this->api)()->postJson('/api/communications/dispatch-due')->assertOk();
    expect(messages($this)->first()->status)->toBe('simulated');

    // A new purchase on Nov 28 moves the cycle forward and cancels the pending reminder.
    ($this->sync)([($this->order)('O-2', '2026-11-28')]);
    goLive($this);
    ($this->api)()->postJson('/api/communications/dispatch-due')->assertOk()->assertJsonPath('data.queued', 0);

    Http::assertNothingSent();
    expect(messages($this)->first()->status)->toBe('suppressed');
});

it('respects consent withdrawal right before delivery and the weekly cap', function () {
    Http::fake();
    grantConsent($this);
    ($this->api)()->postJson('/api/communications/dispatch-due');
    goLive($this, cap: 1);
    ($this->api)()->putJson("/api/accounts/{$this->account}/contacts/{$this->contact}/preferences", ['channel' => 'whatsapp', 'consent_status' => 'withdrawn'])->assertSuccessful();
    ($this->api)()->postJson('/api/communications/dispatch-due')->assertJsonPath('data.queued', 0);
    Http::assertNothingSent();

    grantConsent($this);
    asTenant($this->tenant, fn () => CommunicationMessage::query()->create([
        'account_id' => $this->account, 'contact_id' => $this->contact, 'channel' => 'whatsapp', 'status' => 'sent',
        'dedupe_key' => 'manual:1', 'scheduled_at' => now(), 'metadata' => [],
    ]));
    asTenant($this->tenant, fn () => CommunicationMessage::query()->where('journey_id', $this->journey)->update(['status' => 'simulated', 'suppression_reason' => null]));
    ($this->api)()->postJson('/api/communications/dispatch-due');
    Http::assertNothingSent();
    expect(messages($this)->firstWhere('journey_id', $this->journey)->suppression_reason)->toBe('frequency_cap');
});

it('accepts only signed webhooks and records replies and opt-outs', function () {
    Http::fake(['*' => Http::response(['message_id' => 'wa-1'])]);
    grantConsent($this);
    goLive($this);
    ($this->api)()->postJson('/api/communications/dispatch-due');
    $message = messages($this)->first();
    $secret = ($this->api)()->postJson('/api/communications/settings/rotate-webhook-secret')->assertOk()->json('data.webhook_secret');
    ($this->api)()->getJson('/api/communications/settings')->assertOk()
        ->assertJsonMissingPath('data.gateway.token')->assertJsonPath('data.webhook_configured', true)
        ->assertDontSee('secret-token')->assertDontSee($secret);

    $post = function (array $payload, ?string $key = null) use ($secret) {
        $body = json_encode($payload);

        return $this->call('POST', '/api/webhooks/communications/pets', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $key ?? $secret),
        ], $body);
    };

    $post(['message_id' => $message->id, 'status' => 'delivered'], 'wrong')->assertUnauthorized();
    $post(['message_id' => $message->id, 'status' => 'replied', 'reply' => 'Gracias, ya pedí'])->assertOk();
    $post(['message_id' => $message->id, 'status' => 'delivered'])->assertOk();
    expect(messages($this)->first()->status)->toBe('replied')->and(messages($this)->first()->metadata['reply'])->toBe('Gracias, ya pedí');

    $post(['message_id' => $message->id, 'status' => 'opted_out'])->assertOk();
    $preference = ($this->api)()->getJson("/api/accounts/{$this->account}/contacts/{$this->contact}/preferences")->json('data.0');
    expect($preference['consent_status'])->toBe('withdrawn')->and($preference['is_allowed'])->toBeFalse();
});

it('previews with fictitious data and keeps communications to managers', function () {
    $preview = ($this->api)()->postJson("/api/communications/journeys/{$this->journey}/preview")->assertOk()->json('data');
    expect($preview['body'])->toContain('Andrea')->toContain('[Mascota: Nombre]')->not->toContain('Toby');

    $member = memberOf($this->tenant, Permissions::ROLE_MEMBER);
    actingInTenant($member, $this->tenant)->getJson('/api/communications/messages')->assertOk();
    actingInTenant($member, $this->tenant)->putJson('/api/communications/settings', ['enabled' => true, 'test_mode' => true, 'weekly_frequency_cap' => 3])->assertForbidden();
    actingInTenant($member, $this->tenant)->postJson('/api/communications/dispatch-due')->assertForbidden();
});

/** Connects Bridge (sandbox-like base URL) and links the journey template to an approved WhatsApp template. */
function linkBridge(object $test, array $variables = ['nombre' => 'contact.first_name', 'mascota' => 'object.mascota.nombre', 'producto' => 'product.name']): TestResponse
{
    Sanctum::actingAs(User::factory()->superadmin()->create());
    $test->putJson("/api/admin/tenants/{$test->tenant->id}/bridge", ['api_key' => 'ah_live_good_key_1234'])->assertOk();

    return ($test->api)()->patchJson("/api/communications/templates/{$test->template}", ['bridge' => [
        'phone_number_id' => '1098765', 'template_id' => '1234567890', 'template_name' => 'recompra_croquetas', 'language' => 'es_CO',
        'header_text' => null, 'body' => 'Hola {{nombre}}, a {{mascota}} se le acaba {{producto}}.', 'variables' => $variables,
    ]]);
}

it('sends journey WhatsApp messages through Bridge with the approved template', function () {
    Sleep::fake();
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    Http::fake([
        'bridge.avantu.tech/api/v1/numbers' => Http::response(['items' => [['phone_number_id' => '1098765']]]),
        'bridge.avantu.tech/api/v1/messages' => Http::response(['item' => ['id' => 'msg-1', 'status' => 'queued']], 202),
        'bridge.avantu.tech/api/v1/messages/msg-1' => Http::sequence()
            ->push(['item' => ['id' => 'msg-1', 'status' => 'delivered']])
            ->push(['item' => ['id' => 'msg-1', 'status' => 'read', 'updated_at' => '2026-12-18T15:00:00Z']]),
    ]);
    linkBridge($this)->assertOk()
        ->assertJsonPath('data.bridge.template_name', 'recompra_croquetas')
        ->assertJsonPath('data.body', 'Hola {{ contact.first_name }}, a {{ object.mascota.nombre }} se le acaba {{ product.name }}.');
    grantConsent($this);
    // No relay configured: Bridge is enough to go live.
    ($this->api)()->putJson('/api/communications/settings', ['enabled' => true, 'test_mode' => false, 'weekly_frequency_cap' => 3])->assertOk();

    ($this->api)()->postJson('/api/communications/dispatch-due')->assertOk()->assertJsonPath('data.queued', 1);

    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && $request->url() === 'https://bridge.avantu.tech/api/v1/messages'
        && $request->hasHeader('Authorization', 'Bearer ah_live_good_key_1234')
        && $request['phone_number_id'] === '1098765' && $request['to'] === '573001112233'
        && $request['message']['template']['name'] === 'recompra_croquetas'
        && $request['message']['template']['language'] === ['code' => 'es_CO']
        && $request['message']['template']['components'] === [['type' => 'body', 'parameters' => [
            ['type' => 'text', 'parameter_name' => 'nombre', 'text' => 'Ana'],
            ['type' => 'text', 'parameter_name' => 'mascota', 'text' => 'Toby'],
            ['type' => 'text', 'parameter_name' => 'producto', 'text' => 'Croquetas'],
        ]]]);
    $message = messages($this)->firstWhere('contact_id', $this->contact);
    expect($message->status)->toBe('sent')->and($message->provider_message_id)->toBe('msg-1')
        ->and($message->metadata['provider'])->toBe('bridge')
        ->and($message->metadata['rendered']['body'])->toBe('Hola Ana, a Toby se le acaba Croquetas.');

    $this->artisan('tenants:run communications:bridge-sync')->assertSuccessful();
    $message = messages($this)->firstWhere('contact_id', $this->contact);
    expect($message->status)->toBe('delivered')->and($message->metadata)->not->toHaveKey('read_at');

    // Delivered messages keep being followed until WhatsApp reports them read.
    $this->artisan('tenants:run communications:bridge-sync')->assertSuccessful();
    $message = messages($this)->firstWhere('contact_id', $this->contact);
    expect($message->status)->toBe('delivered')->and($message->metadata['read_at'])->toBe('2026-12-18T15:00:00+00:00');
});

it('fails clearly when Bridge is connected but the WhatsApp template is not linked', function () {
    Sleep::fake();
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    Http::fake(['bridge.avantu.tech/api/v1/numbers' => Http::response(['items' => []]), '*' => Http::response(['message_id' => 'x'])]);
    Sanctum::actingAs(User::factory()->superadmin()->create());
    $this->putJson("/api/admin/tenants/{$this->tenant->id}/bridge", ['api_key' => 'ah_live_good_key_1234'])->assertOk();
    grantConsent($this);
    goLive($this);

    ($this->api)()->postJson('/api/communications/dispatch-due')->assertOk();

    $message = messages($this)->firstWhere('contact_id', $this->contact);
    expect($message->status)->toBe('failed')->and($message->error)->toContain('no está vinculada');
    Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'relay.example.com') || str_contains($request->url(), '/messages'));
});

it('fills a Bridge variable named like a short name by itself and stores aliases as catalog variables', function () {
    Sleep::fake();
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    Http::fake(['bridge.avantu.tech/api/v1/numbers' => Http::response(['items' => []])]);

    linkBridge($this, ['mascota' => 'object.mascota.nombre', 'producto' => 'producto_habitual'])->assertOk()
        ->assertJsonPath('data.bridge.variables', ['nombre' => 'contact.first_name', 'mascota' => 'object.mascota.nombre', 'producto' => 'product.name'])
        ->assertJsonPath('data.body', 'Hola {{ contact.first_name }}, a {{ object.mascota.nombre }} se le acaba {{ product.name }}.');
});

it('saves the variables once per Bridge template and reuses them in the next journey', function () {
    Sleep::fake();
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    Http::fake(['bridge.avantu.tech/api/v1/numbers' => Http::response(['items' => []])]);
    linkBridge($this)->assertOk();

    ($this->api)()->getJson('/api/communications/bridge/templates/1234567890/variables')->assertOk()
        ->assertJsonPath('data.variables', ['nombre' => 'contact.first_name', 'mascota' => 'object.mascota.nombre', 'producto' => 'product.name']);

    // Another journey message linking the same template needs no variables.
    $other = ($this->api)()->postJson('/api/communications/templates', ['key' => 'otra', 'name' => 'Otra', 'channel' => 'whatsapp', 'body' => 'x'])->json('data.id');
    ($this->api)()->patchJson("/api/communications/templates/{$other}", ['bridge' => [
        'phone_number_id' => '1098765', 'template_id' => '1234567890', 'template_name' => 'recompra_croquetas', 'language' => 'es_CO',
        'header_text' => null, 'body' => 'Hola {{nombre}}, a {{mascota}} se le acaba {{producto}}.', 'variables' => [],
    ]])->assertOk()->assertJsonPath('data.bridge.variables.producto', 'product.name');

    // Saved from Plantillas, with catalog names or aliases; unknown data is refused.
    $save = fn (array $variables) => ($this->api)()->putJson('/api/communications/bridge/templates/1234567890/variables', [
        'phone_number_id' => '1098765', 'template_name' => 'recompra_croquetas', 'language' => 'es_CO', 'variables' => $variables,
    ]);
    $save(['producto' => 'ultima_compra'])->assertOk()->assertJsonPath('data.variables.producto', 'purchase.last_date')
        ->assertJsonPath('data.variables.nombre', 'contact.first_name');
    $save(['producto' => 'account.password'])->assertUnprocessable()->assertJsonValidationErrors('variables.producto');
    actingInTenant(memberOf($this->tenant), $this->tenant)->putJson('/api/communications/bridge/templates/1234567890/variables', [
        'phone_number_id' => '1098765', 'template_name' => 'x', 'language' => 'es', 'variables' => [],
    ])->assertForbidden();
});

it('validates the link to a Bridge template', function () {
    Sleep::fake();
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    Http::fake(['bridge.avantu.tech/api/v1/numbers' => Http::response(['items' => []])]);
    linkBridge($this, ['nombre' => 'contact.first_name', 'mascota' => 'account.password'])
        ->assertUnprocessable()->assertJsonValidationErrors(['bridge.variables.mascota', 'bridge.variables.producto']);

    ($this->api)()->postJson('/api/communications/templates', ['key' => 'sms', 'name' => 'SMS', 'channel' => 'sms', 'bridge' => [
        'phone_number_id' => '1098765', 'template_name' => 'x', 'language' => 'es_CO', 'body' => 'Hola',
    ]])->assertUnprocessable()->assertJsonValidationErrors('bridge');
});
