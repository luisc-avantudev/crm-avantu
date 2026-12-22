<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\WhatsAppConversation;
use App\Domain\Communications\Models\WhatsAppMessage;
use App\Domain\Communications\Models\WhatsAppTemplateVariables;
use App\Domain\Communications\WhatsApp\BridgeLine;
use App\Domain\Identity\Actions\RemoveUserFromTenant;
use App\Domain\Identity\Permissions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

const BRIDGE_REPLY_API = 'https://bridge.avantu.tech/api/v1';

beforeEach(function () {
    Sleep::fake();
    Carbon::setTestNow('2026-12-22 15:00:00');
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    $this->useBridge = function ($tenant): int {
        BridgeSettings::save($tenant, new BridgeSettings('ah_live_key_1234', now()->toIso8601String()));
        BridgeLine::save($tenant, new BridgeLine('1098765', 'Principal', '+57 300 000 0000', now()->toIso8601String()));

        return asTenant($tenant, fn () => WhatsAppConversation::query()->create([
            'phone_number_id' => '1098765', 'contact_id' => '573001234567', 'contact_name' => 'Ana WA', 'last_inbound_at' => now()->subDays(2), 'last_message_at' => now()->subDays(2),
        ])->id);
    };
    $this->id = ($this->useBridge)($this->tenant);
    $this->template = [
        'id' => '1234567890', 'name' => 'seguimiento', 'language' => 'es_CO', 'category' => 'UTILITY', 'status' => 'APPROVED',
        'components' => [
            ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Hola {{nombre}}'],
            ['type' => 'BODY', 'text' => 'Seguimos con tu pedido {{pedido}} para {{cliente}}.', 'example' => ['body_text_named_params' => [['param_name' => 'pedido', 'example' => 'A-100']]]],
            ['type' => 'FOOTER', 'text' => 'Escríbenos'],
        ],
    ];
    Http::fake([
        BRIDGE_REPLY_API.'/templates/*' => fn () => Http::response(['item' => $this->template]),
        BRIDGE_REPLY_API.'/templates?*' => fn () => Http::response(['items' => [
            $this->template,
            [...$this->template, 'id' => '2', 'components' => [['type' => 'HEADER', 'format' => 'IMAGE'], ['type' => 'BODY', 'text' => 'Promo']]],
            [...$this->template, 'id' => '3', 'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}']]],
            [...$this->template, 'id' => '4', 'components' => [['type' => 'BODY', 'text' => 'Mira'], ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Ver', 'url' => 'https://x.co/{{1}}']]]]],
            [...$this->template, 'id' => '5', 'status' => 'PAUSED'],
        ], 'page' => 1, 'pages' => 1]),
        BRIDGE_REPLY_API.'/messages' => Http::response(['item' => ['id' => 'hub-9', 'status' => 'queued']], 202),
    ]);
});

afterEach(fn () => Carbon::setTestNow());

it('offers the templates it can send, filled with the customer of the conversation', function () {
    ($this->api)()->getJson("/api/conversations/{$this->id}/templates")->assertOk()
        ->assertJsonPath('data.0.variables.0', ['name' => 'nombre', 'value' => 'Ana WA', 'example' => null]);

    asTenant($this->tenant, function (): void {
        $account = Account::query()->create(['type' => 'person', 'name' => 'Ana Ruiz Gómez', 'phone' => '3001234567']);
        Contact::query()->create(['account_id' => $account->id, 'first_name' => 'Luis', 'is_primary' => true, 'phone' => '3110000000']);
        Contact::query()->create(['account_id' => $account->id, 'first_name' => 'Ana', 'phone' => '300 123 4567']);
        WhatsAppTemplateVariables::remember(['phone_number_id' => '1098765', 'template_id' => '1234567890', 'template_name' => 'seguimiento', 'language' => 'es_CO'], ['cliente' => 'account.name']);
    });
    ($this->api)()->getJson("/api/conversations/{$this->id}/templates")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('meta.hidden', 3)
        ->assertJsonPath('data.0.text', "Hola {{nombre}}\n\nSeguimos con tu pedido {{pedido}} para {{cliente}}.\n\nEscríbenos")
        ->assertJsonPath('data.0.variables', [
            ['name' => 'nombre', 'value' => 'Ana', 'example' => null],
            ['name' => 'pedido', 'value' => '', 'example' => 'A-100'],
            ['name' => 'cliente', 'value' => 'Ana Ruiz Gómez', 'example' => null],
        ]);
});

it('writes with a template after the 24 hours and keeps the text the customer gets', function () {
    $url = "/api/conversations/{$this->id}";
    ($this->api)()->postJson("{$url}/messages", ['content' => 'Hola'])->assertUnprocessable();
    ($this->api)()->postJson("{$url}/template", ['template_id' => '1234567890', 'values' => ['nombre' => 'Ana', 'pedido' => ' ', 'cliente' => 'Ana']])
        ->assertJsonValidationErrors('values.pedido');
    Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/messages'));

    ($this->api)()->postJson("{$url}/template", ['template_id' => '1234567890', 'values' => ['nombre' => 'Ana', 'pedido' => "A-1\n  y A-2", 'cliente' => 'Ana Ruiz']])
        ->assertCreated()->assertJsonPath('data.content', "Hola Ana\n\nSeguimos con tu pedido A-1 y A-2 para Ana Ruiz.\n\nEscríbenos")
        ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.attachments', []);
    $message = asTenant($this->tenant, fn () => WhatsAppMessage::query()->sole());
    expect($message->type)->toBe('template')->and($message->bridge_message_id)->toBe('hub-9');
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/messages') && $request['to'] === '573001234567' && $request['message'] === [
        'type' => 'template',
        'template' => ['name' => 'seguimiento', 'language' => ['code' => 'es_CO'], 'components' => [
            ['type' => 'header', 'parameters' => [['type' => 'text', 'parameter_name' => 'nombre', 'text' => 'Ana']]],
            ['type' => 'body', 'parameters' => [['type' => 'text', 'parameter_name' => 'pedido', 'text' => 'A-1 y A-2'], ['type' => 'text', 'parameter_name' => 'cliente', 'text' => 'Ana Ruiz']]],
        ]],
        'biz_opaque_callback_data' => 'rayo-crm-'.$message->id,
    ]);
});

it('does not send a template that is no longer approved', function () {
    $this->template['status'] = 'PAUSED';
    ($this->api)()->postJson("/api/conversations/{$this->id}/template", ['template_id' => '1234567890', 'values' => []])->assertJsonValidationErrors('template_id');
    Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/messages'));
});

it('does not write with a template to who asked not to be written', function () {
    asTenant($this->tenant, function (): void {
        $account = Account::query()->create(['type' => 'person', 'name' => 'Ana']);
        $contact = Contact::query()->create(['account_id' => $account->id, 'first_name' => 'Ana', 'phone' => '+57 300 1234567']);
        ContactCommunicationPreference::query()->create(['account_id' => $account->id, 'contact_id' => $contact->id, 'channel' => 'whatsapp', 'is_allowed' => false, 'consent_status' => 'withdrawn']);
    });
    ($this->api)()->getJson("/api/conversations/{$this->id}/templates")->assertUnprocessable();
    ($this->api)()->postJson("/api/conversations/{$this->id}/template", ['template_id' => '1234567890', 'values' => []])->assertUnprocessable();
    Http::assertNothingSent();
});

it('assigns, resolves and reopens a conversation', function () {
    $agent = memberOf($this->tenant, Permissions::ROLE_ADMIN);
    $url = "/api/conversations/{$this->id}";
    ($this->api)()->patchJson($url, [])->assertUnprocessable();
    ($this->api)()->patchJson($url, ['status' => 'snoozed'])->assertJsonValidationErrors('status');
    ($this->api)()->patchJson($url, ['assigned_to' => ownerOf(createTenant(['slug' => 'other']))->id])->assertJsonValidationErrors('assigned_to');
    ($this->api)()->patchJson($url, ['assigned_to' => $agent->id])->assertOk()
        ->assertJsonPath('data.assignee', $agent->name)->assertJsonPath('data.assignee_id', $agent->id)->assertJsonPath('data.status', 'open');

    ($this->api)()->getJson('/api/conversations?assigned=none')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.can_manage', true)
        ->assertJsonPath('meta.counts', ['all' => 1, 'assigned' => 1, 'none' => 0]);
    ($this->api)()->getJson('/api/conversations?assigned=any')->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1);
    ($this->api)()->getJson('/api/conversations?assigned=me')->assertJsonCount(0, 'data');
    actingInTenant($agent, $this->tenant)->getJson('/api/conversations?assigned=me')->assertJsonCount(1, 'data');

    ($this->api)()->patchJson($url, ['status' => 'resolved'])->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.assignee_id', $agent->id);
    ($this->api)()->getJson('/api/conversations')->assertJsonCount(0, 'data');
    ($this->api)()->getJson('/api/conversations?status=resolved')->assertJsonCount(1, 'data');
    ($this->api)()->patchJson($url, ['status' => 'open'])->assertOk()->assertJsonPath('data.status', 'open');

    asTenant($this->tenant, fn () => app(RemoveUserFromTenant::class)->handle($agent));
    ($this->api)()->getJson('/api/conversations?assigned=none')->assertJsonCount(1, 'data');
});

it('only lets who can manage accounts of the same company act on a conversation', function () {
    $other = createTenant(['slug' => 'other', 'plan' => 'growth']);
    ($this->useBridge)($other);
    foreach ([[memberOf($this->tenant), $this->tenant, 403], [ownerOf($other), $other, 404]] as [$user, $tenant, $status]) {
        actingInTenant($user, $tenant)->patchJson("/api/conversations/{$this->id}", ['status' => 'resolved'])->assertStatus($status);
        actingInTenant($user, $tenant)->getJson("/api/conversations/{$this->id}/templates")->assertStatus($status);
        actingInTenant($user, $tenant)->postJson("/api/conversations/{$this->id}/template", ['template_id' => '1234567890', 'values' => []])->assertStatus($status);
    }
    expect(asTenant($this->tenant, fn () => WhatsAppConversation::query()->sole()->status))->toBe('open');
    Http::assertNothingSent();
});
