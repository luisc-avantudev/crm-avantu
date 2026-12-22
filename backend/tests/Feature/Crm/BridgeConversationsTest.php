<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\WhatsAppConversation;
use App\Domain\Communications\Models\WhatsAppMessage;
use App\Domain\Communications\WhatsApp\BridgeLine;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

const BRIDGE_CHAT_API = 'https://bridge.avantu.tech/api/v1';

beforeEach(function () {
    Sleep::fake();
    Carbon::setTestNow('2026-12-22 15:00:00');
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech', 'app.url' => 'https://crm.example.com']);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    $this->admin = function () {
        Sanctum::actingAs(User::factory()->superadmin()->create());

        return $this;
    };
    $this->url = "/api/admin/tenants/{$this->tenant->id}/whatsapp";
    BridgeSettings::save($this->tenant, new BridgeSettings('ah_live_key_1234', now()->toIso8601String()));
});

afterEach(fn () => Carbon::setTestNow());

function fakeBridgeLine(array $extra = []): void
{
    Http::fake($extra + [
        BRIDGE_CHAT_API.'/numbers' => Http::response(['items' => [
            ['phone_number_id' => '1098765', 'display_phone_number' => '+57 300 000 0000', 'label' => 'Holanda Pets'],
            ['phone_number_id' => '2222222', 'display_phone_number' => '+57 311 111 1111', 'label' => 'Bodega'],
        ]]),
        BRIDGE_CHAT_API.'/event-subscriptions' => fn (HttpRequest $request) => $request->method() === 'POST'
            ? Http::response(['item' => ['id' => $request->hasHeader('Authorization', 'Bearer ah_live_other_5678') ? 'sub-2' : 'sub-1'], 'webhook_secret' => 'whsec-1'], 201)
            : Http::response(['items' => []]),
        BRIDGE_CHAT_API.'/event-subscriptions/*' => Http::response(['ok' => true]),
        BRIDGE_CHAT_API.'/messages' => Http::response(['item' => ['id' => 'hub-1', 'status' => 'queued']], 202),
    ]);
}

function connectLine(object $test, string $line = '1098765'): void
{
    ($test->admin)()->putJson($test->url, ['provider' => 'bridge', 'phone_number_id' => $line])->assertOk();
    $test->tenant->refresh();
}

/** A customer's message as Bridge delivers it (sample from Avantu's other CRM). */
function bridgeMessage(string $id = 'wamid.IN', array $message = [], array $event = []): array
{
    return [
        'channel' => ['phoneNumberId' => '1098765'],
        'contact' => ['name' => 'Ana Ruiz', 'waId' => '573001234567'],
        'eventType' => 'message',
        'providerEventId' => $id,
        'message' => ['id' => $id, 'from' => '573001234567', 'text' => '¿Tienen Dog Chow?', 'type' => 'text', 'content' => ['body' => '¿Tienen Dog Chow?'], 'timestamp' => (string) now()->timestamp, ...$message],
        ...$event,
    ];
}

function deliver(object $test, array $event, string $secret = 'whsec-1', string $slug = 'pets'): TestResponse
{
    $body = json_encode($event);

    return $test->call('POST', "/api/webhooks/bridge/{$slug}/messages", server: [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_AVANTU_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $secret),
    ], content: $body);
}

it('connects a line of the saved Bridge key and never shows the secret', function () {
    fakeBridgeLine();
    ($this->admin)()->getJson("{$this->url}/lines")->assertOk()->assertJsonPath('data.0', ['id' => '1098765', 'name' => 'Holanda Pets', 'phone' => '+57 300 000 0000']);
    ($this->admin)()->putJson($this->url, ['provider' => 'bridge', 'phone_number_id' => '999'])->assertJsonValidationErrors('phone_number_id');
    ($this->admin)()->putJson($this->url, ['provider' => 'own'])->assertJsonValidationErrors('provider');

    $saved = ($this->admin)()->putJson($this->url, ['provider' => 'bridge', 'phone_number_id' => '1098765'])->assertOk()
        ->assertJsonPath('data.provider', 'bridge')->assertJsonPath('data.chatwoot', null)
        ->assertJsonPath('data.bridge.name', 'Holanda Pets')->assertJsonPath('data.bridge.instant', true);
    expect($saved->getContent())->not->toContain('whsec-1')->not->toContain('ah_live');
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && $request['callback_url'] === 'https://crm.example.com/api/webhooks/bridge/pets/messages'
        && $request['phone_number_id'] === '1098765' && $request['events'] === ['message', 'status']);

    ($this->api)()->getJson('/api/tenant')->assertJsonPath('data.features.conversations', true);
    ($this->api)()->putJson($this->url, ['provider' => 'bridge', 'phone_number_id' => '1098765'])->assertForbidden();
    ($this->admin)()->deleteJson($this->url)->assertOk()->assertJsonPath('data.provider', null);
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/event-subscriptions/sub-1'));
    expect(BridgeSettings::of($this->tenant->refresh())->configured())->toBeTrue();
});

it('needs a Bridge key first', function () {
    Http::fake();
    BridgeSettings::save($this->tenant, null);
    ($this->admin)()->getJson("{$this->url}/lines")->assertUnprocessable()->assertJsonPath('message', 'Primero conecta la empresa con Bridge.');
    ($this->admin)()->putJson($this->url, ['provider' => 'bridge', 'phone_number_id' => '1098765'])->assertUnprocessable();
    Http::assertNothingSent();
});

it('keeps the key while conversations use it, and moves the subscription to a new key', function () {
    fakeBridgeLine();
    connectLine($this);
    $url = "/api/admin/tenants/{$this->tenant->id}/bridge";
    ($this->admin)()->deleteJson($url)->assertUnprocessable();

    ($this->admin)()->putJson($url, ['api_key' => 'ah_live_other_5678'])->assertOk();
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/sub-1') && $request->hasHeader('Authorization', 'Bearer ah_live_key_1234'));
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && $request->hasHeader('Authorization', 'Bearer ah_live_other_5678'));
    expect(BridgeLine::of($this->tenant->refresh())->webhookSecret)->toBe('whsec-1');
});

it('rejects a new key without the line in use', function () {
    fakeBridgeLine([BRIDGE_CHAT_API.'/numbers' => fn (HttpRequest $request) => Http::response(['items' => $request->hasHeader('Authorization', 'Bearer ah_live_key_1234')
        ? [['phone_number_id' => '1098765', 'label' => 'Holanda Pets']] : [['phone_number_id' => '5', 'label' => 'Otra']]])]);
    connectLine($this);
    ($this->admin)()->putJson("/api/admin/tenants/{$this->tenant->id}/bridge", ['api_key' => 'ah_live_other_5678'])->assertJsonValidationErrors('api_key');
    expect(BridgeSettings::of($this->tenant->refresh())->apiKey)->toBe('ah_live_key_1234');
});

it('stores each message once and shows it with its CRM account', function () {
    fakeBridgeLine();
    connectLine($this);
    $account = asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Ana Ruiz Gómez', 'phone' => '300 123 4567']));

    deliver($this, bridgeMessage())->assertOk()->assertJsonPath('applied', true);
    deliver($this, bridgeMessage())->assertOk()->assertJsonPath('applied', false);
    deliver($this, bridgeMessage('wamid.IMG', ['text' => null, 'type' => 'image', 'content' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']]))->assertJsonPath('applied', true);

    $list = ($this->api)()->getJson('/api/conversations')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.contact_name', 'Ana Ruiz')->assertJsonPath('data.0.contact_phone', '+573001234567')
        ->assertJsonPath('data.0.unread_count', 2)->assertJsonPath('data.0.can_reply', true)
        ->assertJsonPath('data.0.last_message.has_attachments', true)
        ->assertJsonPath('data.0.account', ['id' => $account->id, 'name' => 'Ana Ruiz Gómez'])
        ->assertJsonPath('meta.provider', 'bridge')->assertJsonPath('meta.chatwoot_url', null);
    $id = $list->json('data.0.id');
    ($this->api)()->getJson("/api/conversations/{$id}/messages")->assertOk()
        ->assertJsonPath('data.0.content', '¿Tienen Dog Chow?')->assertJsonPath('data.0.direction', 'incoming')
        ->assertJsonPath('data.1.attachments', [['type' => 'image', 'url' => null, 'name' => null]]);
    ($this->api)()->getJson('/api/conversations?search=dog')->assertJsonCount(1, 'data')->assertJsonPath('data.0.unread_count', 0);
    ($this->api)()->getJson('/api/conversations?search=%25')->assertJsonCount(0, 'data');
    ($this->api)()->getJson('/api/conversations?status=resolved')->assertJsonCount(0, 'data');
});

it('refuses unsigned events and ignores the ones of other lines', function () {
    fakeBridgeLine();
    deliver($this, bridgeMessage())->assertUnauthorized();
    connectLine($this);
    deliver($this, bridgeMessage(), 'wrong')->assertUnauthorized();
    deliver($this, bridgeMessage(event: ['channel' => ['phoneNumberId' => '2222222']]))->assertOk()->assertJsonPath('applied', false);
    deliver($this, ['eventType' => 'unknown'])->assertOk()->assertJsonPath('applied', false);
    expect(asTenant($this->tenant, fn () => WhatsAppConversation::query()->count()))->toBe(0);
});

it('replies through Bridge and follows the delivery without going back', function () {
    fakeBridgeLine();
    connectLine($this);
    deliver($this, bridgeMessage())->assertOk();
    $id = asTenant($this->tenant, fn () => WhatsAppConversation::query()->value('id'));

    $reply = ($this->api)()->postJson("/api/conversations/{$id}/messages", ['content' => 'Sí, tenemos.'])->assertCreated()
        ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.sender', $this->owner->name)->json('data.id');
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/messages') && $request['to'] === '573001234567'
        && $request['phone_number_id'] === '1098765' && $request['message']['text'] === ['body' => 'Sí, tenemos.']);

    $status = fn (string $value, array $extra = []): array => ['channel' => ['phoneNumberId' => '1098765'], 'eventType' => 'status', 'outbound' => ['id' => 'hub-1'], 'status' => ['messageId' => 'wamid.OUT', 'status' => $value, ...$extra]];
    deliver($this, $status('read'))->assertJsonPath('applied', true);
    deliver($this, $status('delivered'))->assertJsonPath('applied', false);
    $message = asTenant($this->tenant, fn () => WhatsAppMessage::query()->find($reply));
    expect($message->status)->toBe('read')->and($message->provider_message_id)->toBe('wamid.OUT');
    // The hub's own notice of that reply does not duplicate it.
    deliver($this, bridgeMessage('wamid.OUT', event: ['eventType' => 'notification', 'direction' => 'outbound', 'outbound' => ['id' => 'hub-1']]))->assertJsonPath('applied', false);
    expect(asTenant($this->tenant, fn () => WhatsAppMessage::query()->count()))->toBe(2);
    ($this->api)()->getJson('/api/audit-log')->assertJsonPath('data.0.event', 'whatsapp_reply');
});

it('matches a status that only brings the CRM reference', function () {
    fakeBridgeLine([BRIDGE_CHAT_API.'/messages' => Http::response(['ok' => true], 202)]);
    connectLine($this);
    deliver($this, bridgeMessage())->assertOk();
    $id = asTenant($this->tenant, fn () => WhatsAppConversation::query()->value('id'));
    $reply = ($this->api)()->postJson("/api/conversations/{$id}/messages", ['content' => 'Hola'])->assertCreated()->json('data.id');
    deliver($this, ['status' => ['messageId' => 'wamid.X', 'status' => 'failed', 'businessOpaqueCallbackData' => "rayo-crm-{$reply}", 'errors' => [['title' => 'Undeliverable']]]])->assertJsonPath('applied', true);
    ($this->api)()->getJson("/api/conversations/{$id}/messages")->assertJsonPath('data.1.status', 'failed')->assertJsonPath('data.1.error', 'Undeliverable');
});

it('keeps a reply that Bridge did not take as not delivered', function () {
    fakeBridgeLine([BRIDGE_CHAT_API.'/messages' => Http::response(['error' => ['message' => 'boom']], 500)]);
    connectLine($this);
    deliver($this, bridgeMessage())->assertOk();
    $id = asTenant($this->tenant, fn () => WhatsAppConversation::query()->value('id'));
    ($this->api)()->postJson("/api/conversations/{$id}/messages", ['content' => 'Hola'])->assertStatus(502);
    ($this->api)()->getJson("/api/conversations/{$id}/messages")->assertJsonPath('data.1.status', 'failed');
    Http::assertSentCount(4);
});

it('closes the window after 24 hours and lets members only read', function () {
    fakeBridgeLine();
    connectLine($this);
    deliver($this, bridgeMessage())->assertOk();
    $id = asTenant($this->tenant, fn () => WhatsAppConversation::query()->value('id'));
    actingInTenant(memberOf($this->tenant), $this->tenant)->getJson("/api/conversations/{$id}/messages")->assertOk();
    actingInTenant(memberOf($this->tenant), $this->tenant)->postJson("/api/conversations/{$id}/messages", ['content' => 'Hola'])->assertForbidden();
    Carbon::setTestNow(now()->addHours(25));
    ($this->api)()->postJson("/api/conversations/{$id}/messages", ['content' => 'Hola'])->assertUnprocessable();
    Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/messages'));
});

it('takes a message sent from the company\'s phone as its own', function () {
    fakeBridgeLine();
    connectLine($this);
    deliver($this, bridgeMessage('wamid.ECHO', ['from' => '573000000000', 'to' => '573001234567', 'text' => 'Desde el celular']))->assertJsonPath('applied', true);
    ($this->api)()->getJson('/api/conversations')->assertJsonPath('data.0.contact_phone', '+573001234567')
        ->assertJsonPath('data.0.last_message.direction', 'outgoing')->assertJsonPath('data.0.unread_count', 0)->assertJsonPath('data.0.can_reply', false);
});

it('fetches messages every minute when Bridge cannot notify, in order and once', function () {
    config(['app.url' => 'http://localhost']);
    $older = bridgeMessage('wamid.1', ['text' => 'Primero', 'timestamp' => (string) now()->subMinutes(2)->timestamp]);
    fakeBridgeLine([
        // The second event comes as a summary, so its detail is read.
        BRIDGE_CHAT_API.'/events?*' => Http::response(['items' => [['id' => 'ev-2', 'event_type' => 'message'], ['id' => 'ev-1', 'normalized' => $older]]]),
        BRIDGE_CHAT_API.'/events/ev-2' => Http::response(['item' => ['id' => 'ev-2', 'normalized_json' => json_encode(bridgeMessage('wamid.2', ['text' => 'Segundo']))]]),
    ]);
    connectLine($this);
    expect(BridgeLine::of($this->tenant)->webhookSecret)->toBeNull();
    Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'event-subscriptions'));

    foreach ([1, 2] as $run) {
        $this->artisan('tenants:run', ['artisan_command' => 'conversations:bridge-sync'])->assertSuccessful();
    }
    expect(asTenant($this->tenant, fn () => WhatsAppMessage::query()->orderBy('id')->pluck('body')->all()))->toBe(['Primero', 'Segundo']);
    expect(Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/events/ev-2')))->toHaveCount(1);
    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'phone_number_id=1098765') && str_contains($request->url(), 'since='));
});

it('never mixes the conversations of two companies', function () {
    fakeBridgeLine();
    connectLine($this);
    deliver($this, bridgeMessage())->assertOk();
    $id = asTenant($this->tenant, fn () => WhatsAppConversation::query()->value('id'));

    $other = createTenant(['slug' => 'other', 'plan' => 'growth']);
    $owner = ownerOf($other);
    BridgeSettings::save($other, new BridgeSettings('ah_live_key_9999', now()->toIso8601String()));
    ($this->admin)()->putJson("/api/admin/tenants/{$other->id}/whatsapp", ['provider' => 'bridge', 'phone_number_id' => '1098765'])->assertOk();
    actingInTenant($owner, $other)->getJson('/api/conversations')->assertOk()->assertJsonCount(0, 'data');
    actingInTenant($owner, $other)->getJson("/api/conversations/{$id}/messages")->assertNotFound();
    actingInTenant($owner, $other)->postJson("/api/conversations/{$id}/messages", ['content' => 'Hola'])->assertNotFound();
    expect(asTenant($other, fn () => WhatsAppMessage::query()->count()))->toBe(0);
});
