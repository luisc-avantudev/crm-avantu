<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

const CHATWOOT = 'https://chatwoot.example.com/api/v1/accounts/7';

beforeEach(function () {
    config(['integrations.allow_private_networks' => true]);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    $this->admin = function () {
        Sanctum::actingAs(User::factory()->superadmin()->create());

        return $this;
    };
    $this->url = "/api/admin/tenants/{$this->tenant->id}/whatsapp";
    $this->access = ['base_url' => 'https://chatwoot.example.com/', 'account_id' => 7, 'token' => 'cw-secret-token-9876'];
});

/** A conversation as Chatwoot returns it, reduced to the fields that matter. */
function chatwootConversation(array $extra = []): array
{
    return [
        'id' => 12, 'inbox_id' => 3, 'status' => 'open', 'can_reply' => true, 'unread_count' => 2, 'last_activity_at' => 1766400000,
        'meta' => ['sender' => ['name' => 'Ana Ruiz', 'phone_number' => '+573001234567'], 'assignee' => ['name' => 'Carla']],
        'last_non_activity_message' => ['content' => '¿Tienen Dog Chow?', 'message_type' => 0],
        ...$extra,
    ];
}

function fakeChatwoot(array $extra = []): void
{
    Http::fake($extra + [
        CHATWOOT.'/inboxes' => fn (HttpRequest $request) => $request->hasHeader('api-access-token', 'cw-secret-token-9876')
            ? Http::response(['payload' => [
                ['id' => 1, 'name' => 'Sitio web', 'channel_type' => 'Channel::WebWidget'],
                ['id' => 2, 'name' => 'Puente', 'channel_type' => 'Channel::Api', 'hmac_token' => 'leak-hmac'],
                ['id' => 3, 'name' => 'WhatsApp Holanda', 'channel_type' => 'Channel::Whatsapp', 'phone_number' => '+573000000000', 'provider_config' => ['api_key' => 'leak-meta-token']],
            ]])
            : Http::response(['errors' => ['Invalid Access Token']], 401),
        'https://chatwoot.example.com/api/v1/profile' => fn (HttpRequest $request) => $request->hasHeader('api-access-token', 'cw-secret-token-9876')
            ? Http::response(['access_token' => 'cw-secret-token-9876', 'accounts' => [['id' => 7, 'name' => 'Holanda Pets']]])
            : Http::response(['error' => 'Invalid Access Token'], 401),
        CHATWOOT.'/conversations?*' => Http::response(['data' => ['meta' => ['mine_count' => 0, 'assigned_count' => 22, 'unassigned_count' => 8, 'all_count' => 30], 'payload' => [
            chatwootConversation(),
            chatwootConversation(['id' => 13, 'meta' => ['sender' => ['name' => 'Desconocido', 'phone_number' => '+573119998877']]]),
        ]]]),
        CHATWOOT.'/conversations/12' => Http::response(chatwootConversation()),
        CHATWOOT.'/conversations/50' => Http::response(chatwootConversation(['id' => 50, 'inbox_id' => 1])),
        CHATWOOT.'/conversations/60' => Http::response(chatwootConversation(['id' => 60, 'can_reply' => false])),
        CHATWOOT.'/conversations/12/messages*' => fn (HttpRequest $request) => $request->method() === 'POST'
            ? Http::response(['id' => 903, 'content' => $request['content'], 'message_type' => 1, 'status' => 'sent', 'created_at' => 1766400100])
            : Http::response(['payload' => [
                ['id' => 901, 'content' => '¿Tienen Dog Chow?', 'message_type' => 0, 'created_at' => 1766400000, 'sender' => ['name' => 'Ana Ruiz'],
                    'attachments' => [['file_type' => 'image', 'data_url' => 'https://chatwoot.example.com/foto.jpg'], ['file_type' => 'file', 'data_url' => 'javascript:alert(1)']]],
                ['id' => 902, 'content' => 'Cliente frecuente', 'message_type' => 1, 'private' => true, 'created_at' => 1766400050],
            ]]),
    ]);
}

function connectChatwoot(object $test, int $inbox = 3): void
{
    ($test->admin)()->putJson($test->url, [...$test->access, 'provider' => 'chatwoot', 'inbox_id' => $inbox])->assertOk();
}

it('lets the superadmin test the access and choose an inbox without leaking credentials', function () {
    fakeChatwoot();
    ($this->admin)()->getJson($this->url)->assertOk()->assertJsonPath('data', ['provider' => null, 'chatwoot' => null, 'bridge' => null]);

    ($this->admin)()->postJson("{$this->url}/inboxes", [...$this->access, 'token' => 'wrong'])
        ->assertJsonValidationErrors(['token' => 'no reconoce este token']);
    $inboxes = ($this->admin)()->postJson("{$this->url}/inboxes", $this->access)->assertOk()
        ->assertJsonPath('data', [
            ['id' => 3, 'name' => 'WhatsApp Holanda', 'phone' => '+573000000000', 'is_whatsapp' => true],
            ['id' => 2, 'name' => 'Puente', 'phone' => null, 'is_whatsapp' => false],
        ]);
    expect($inboxes->getContent())->not->toContain('leak');

    ($this->admin)()->putJson($this->url, [...$this->access, 'provider' => 'chatwoot', 'inbox_id' => 1])->assertJsonValidationErrors('inbox_id');
    ($this->admin)()->putJson($this->url, [...$this->access, 'provider' => 'own', 'inbox_id' => 3])->assertJsonValidationErrors('provider');
    $saved = ($this->admin)()->putJson($this->url, [...$this->access, 'provider' => 'chatwoot', 'inbox_id' => 3])->assertOk()
        ->assertJsonPath('data.chatwoot.base_url', 'https://chatwoot.example.com')
        ->assertJsonPath('data.chatwoot.token_hint', '…9876');
    expect($saved->getContent())->not->toContain('cw-secret');
    expect(DB::table('tenants')->where('id', $this->tenant->id)->value('settings'))->not->toContain('cw-secret');
    ($this->admin)()->getJson("/api/admin/tenants/{$this->tenant->id}")->assertJsonPath('data.whatsapp_provider', 'chatwoot');
    ($this->api)()->getJson('/api/tenant')->assertJsonPath('data.features.conversations', true);

    ($this->admin)()->deleteJson($this->url)->assertOk()->assertJsonPath('data.provider', null);
    ($this->api)()->getJson('/api/tenant')->assertJsonPath('data.features.conversations', false);
});

it('says which part of the access is wrong', function () {
    // A phone number typed as the account number: Chatwoot answers 404, or 401 when the account is someone else's.
    fakeChatwoot([
        'https://chatwoot.example.com/api/v1/accounts/3104646168/inboxes' => Http::response(['error' => 'Resource could not be found'], 404),
        'https://chatwoot.example.com/api/v1/accounts/8/inboxes' => Http::response(['error' => 'You are not authorized to access this account'], 401),
        'https://web.example.com/*' => Http::response('Not found', 404),
    ]);
    foreach ([3104646168, 8] as $account) {
        $response = ($this->admin)()->postJson("{$this->url}/inboxes", [...$this->access, 'account_id' => $account])
            ->assertJsonValidationErrors(['account_id' => 'Puedes usar: 7 (Holanda Pets).']);
        expect($response->getContent())->not->toContain('cw-secret');
    }
    ($this->admin)()->putJson($this->url, [...$this->access, 'provider' => 'chatwoot', 'account_id' => 8, 'inbox_id' => 3])->assertJsonValidationErrors('account_id');
    ($this->admin)()->postJson("{$this->url}/inboxes", [...$this->access, 'base_url' => 'https://web.example.com'])->assertJsonValidationErrors('base_url');
});

it('reuses the saved token only with the server it was given for', function () {
    fakeChatwoot(['https://other.example.com/*' => Http::response(['payload' => []])]);
    connectChatwoot($this);
    $access = ['base_url' => 'https://chatwoot.example.com', 'account_id' => 7];
    ($this->admin)()->postJson("{$this->url}/inboxes", $access)->assertOk()->assertJsonCount(2, 'data');
    ($this->admin)()->postJson("{$this->url}/inboxes", [...$access, 'base_url' => 'https://other.example.com'])->assertJsonValidationErrors('token');
    Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'other.example.com'));
});

it('refuses addresses that are not a public HTTPS server', function (string $url) {
    config(['integrations.allow_private_networks' => false]);
    Http::fake();
    ($this->admin)()->postJson("{$this->url}/inboxes", [...$this->access, 'base_url' => $url])->assertJsonValidationErrors('base_url');
    Http::assertNothingSent();
})->with(['http://chatwoot.example.com', 'https://127.0.0.1', 'https://localhost', 'https://chatwoot.example.com/app/accounts/7', 'https://chatwoot.example.com/?a=1']);

it('keeps the settings for the platform administrator', function () {
    Http::fake();
    ($this->api)()->getJson($this->url)->assertForbidden();
    ($this->api)()->putJson($this->url, [...$this->access, 'provider' => 'chatwoot', 'inbox_id' => 3])->assertForbidden();
    Http::assertNothingSent();
});

it('lists conversations with the CRM account of each phone', function () {
    fakeChatwoot();
    connectChatwoot($this);
    $account = app(TenantContext::class)->run($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Ana Ruiz Gómez', 'phone' => '300 123 4567']));

    ($this->api)()->getJson('/api/conversations?status=all&search=dog&page=1')->assertOk()
        ->assertJsonPath('data.0.id', 12)
        ->assertJsonPath('data.0.account', ['id' => $account->id, 'name' => 'Ana Ruiz Gómez'])
        ->assertJsonPath('data.0.assignee', 'Carla')
        ->assertJsonPath('data.0.last_message.content', '¿Tienen Dog Chow?')
        ->assertJsonPath('data.1.account', null)
        ->assertJsonPath('meta.has_more', true);
    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/conversations?')
        && str_contains($request->url(), 'inbox_id=3') && str_contains($request->url(), 'q=dog') && str_contains($request->url(), 'status=all'));
});

it('shows messages, marks internal notes and drops unsafe links', function () {
    fakeChatwoot();
    connectChatwoot($this);
    ($this->api)()->getJson('/api/conversations/12/messages')->assertOk()
        ->assertJsonPath('data.0.direction', 'incoming')
        ->assertJsonPath('data.0.attachments', [['type' => 'image', 'url' => 'https://chatwoot.example.com/foto.jpg', 'name' => null]])
        ->assertJsonPath('data.1.private', true)
        ->assertJsonPath('meta.conversation.can_reply', true);
});

it('does not open conversations of other inboxes of the same Chatwoot account', function () {
    fakeChatwoot();
    connectChatwoot($this);
    ($this->api)()->getJson('/api/conversations/50/messages')->assertNotFound();
    ($this->api)()->postJson('/api/conversations/50/messages', ['content' => 'Hola'])->assertNotFound();
    Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '/conversations/50/messages'));
});

it('replies inside the 24-hour window only, and records who wrote', function () {
    fakeChatwoot();
    connectChatwoot($this);
    ($this->api)()->postJson('/api/conversations/12/messages', ['content' => 'Sí, tenemos.'])->assertCreated()->assertJsonPath('data.direction', 'outgoing');
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && $request['content'] === 'Sí, tenemos.' && $request['private'] === false);
    ($this->api)()->getJson('/api/audit-log')->assertOk()->assertJsonPath('data.0.event', 'whatsapp_reply');

    ($this->api)()->postJson('/api/conversations/60/messages', ['content' => 'Hola'])->assertUnprocessable();
    ($this->api)()->postJson('/api/conversations/12/messages', ['content' => ''])->assertJsonValidationErrors('content');
    Http::assertNotSent(fn (HttpRequest $request) => $request->method() === 'POST' && str_contains($request->url(), '/conversations/60/'));
});

it('lets members read but not reply', function () {
    fakeChatwoot();
    connectChatwoot($this);
    $member = memberOf($this->tenant);
    actingInTenant($member, $this->tenant)->getJson('/api/conversations')->assertOk();
    actingInTenant($member, $this->tenant)->postJson('/api/conversations/12/messages', ['content' => 'Hola'])->assertForbidden();
});

it('never uses one company\'s connection for another', function () {
    fakeChatwoot();
    connectChatwoot($this);
    $other = createTenant(['slug' => 'other', 'plan' => 'growth']);
    $owner = ownerOf($other);
    actingInTenant($owner, $other)->getJson('/api/conversations')->assertNotFound();
    actingInTenant($owner, $other)->getJson('/api/conversations/12/messages')->assertNotFound();
    actingInTenant($owner, $this->tenant)->getJson('/api/conversations')->assertForbidden();
    expect(Tenant::query()->find($other->id)->settings['whatsapp'] ?? null)->toBeNull();
});

it('answers clearly when Chatwoot is down', function () {
    fakeChatwoot([CHATWOOT.'/conversations?*' => Http::response('oops', 500)]);
    connectChatwoot($this);
    ($this->api)()->getJson('/api/conversations')->assertStatus(502)->assertJsonPath('message', 'Chatwoot respondió con un error (500).');
});

it('separates assigned and unassigned conversations with their counts', function () {
    fakeChatwoot();
    connectChatwoot($this);
    ($this->api)()->getJson('/api/conversations?assigned=none')->assertOk()
        ->assertJsonPath('meta.total', 8)->assertJsonPath('meta.has_more', false)->assertJsonPath('meta.counts', ['all' => 30, 'assigned' => 22, 'none' => 8]);
    ($this->api)()->getJson('/api/conversations?assigned=any')->assertOk()->assertJsonPath('meta.total', 22);
    foreach (['unassigned', 'assigned'] as $type) {
        Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), "assignee_type={$type}"));
    }
});
