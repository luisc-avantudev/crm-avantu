<?php

use App\Domain\Communications\Support\EmailChannel;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;

const EMAIL_BRIDGE = 'https://bridge.avantu.tech/api/v1';
const EMAIL_ACCOUNT = '20000000-0000-4000-8000-000000000002';
const EMAIL_SMTP = '10000000-0000-4000-8000-000000000001';

beforeEach(function () {
    Sleep::fake();
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth', 'settings' => ['bridge' => ['api_key' => 'ah_live_good_key_1234']]]);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    $this->account = [
        'id' => EMAIL_ACCOUNT, 'client_id' => '30000000-0000-4000-8000-000000000003', 'provider' => 'mailrelay',
        'account_host' => 'pets.ipzmarketing.com', 'name' => 'Boletines', 'from_email' => 'hola@example.com', 'from_name' => 'Pets',
        'marketing_enabled' => true, 'transactional_enabled' => true, 'active' => true,
    ];
    $this->smtp = ['id' => EMAIL_SMTP, 'name' => 'Ventas', 'from_email' => 'ventas@example.com', 'active' => true];
    $this->body = ['account_host' => 'https://Pets.ipzmarketing.com/admin', 'name' => 'Boletines', 'api_key' => 'mailrelay-secret', 'from_email' => 'hola@example.com'];
});

it('manages Mailrelay accounts in Bridge without storing or returning their key', function () {
    $url = '/api/communications/bridge/email-profiles';
    Http::fake([
        EMAIL_BRIDGE.'/email-profiles/*/verify' => Http::response(['item' => [...$this->account, 'verification' => ['key' => 'ok', 'marketing' => 'ok', 'extra' => 'x']]]),
        EMAIL_BRIDGE.'/email-profiles/*/audiences*' => Http::response(['items' => [['id' => 42, 'name' => 'Clientes', 'extra' => 1]], 'next_page' => 2]),
        EMAIL_BRIDGE.'/email-profiles/*' => Http::response(['item' => [...$this->account, 'active' => false]]),
        EMAIL_BRIDGE.'/email-profiles' => fn (HttpRequest $request) => $request->method() === 'POST'
            ? Http::response(['item' => [...$this->account, 'api_key' => 'mailrelay-secret']], 201)
            : Http::response(['items' => [$this->account]]),
    ]);

    ($this->api)()->getJson($url)->assertOk()->assertJsonPath('data.0.account_host', 'pets.ipzmarketing.com')->assertJsonPath('data.0.verification', null);

    // The address pasted from the browser is cut down to the account domain.
    $created = ($this->api)()->postJson($url, $this->body)->assertCreated();
    expect($created->json('data'))->not->toHaveKeys(['api_key', 'client_id']);
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && $request->url() === EMAIL_BRIDGE.'/email-profiles'
        && $request->data() === ['provider' => 'mailrelay', 'account_host' => 'pets.ipzmarketing.com', 'name' => 'Boletines', 'api_key' => 'mailrelay-secret', 'from_email' => 'hola@example.com']);

    // A blank key is not sent, so Bridge keeps the saved one.
    ($this->api)()->patchJson($url.'/'.EMAIL_ACCOUNT, ['active' => false, 'api_key' => ''])->assertOk()->assertJsonPath('data.active', false);
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PATCH' && $request->data() === ['active' => false]);

    ($this->api)()->postJson($url.'/'.EMAIL_ACCOUNT.'/verify')->assertOk()->assertJsonPath('data.verification', ['key' => 'ok', 'marketing' => 'ok']);
    ($this->api)()->getJson($url.'/'.EMAIL_ACCOUNT.'/audiences?page=1')->assertOk()
        ->assertJsonPath('data', [['id' => 42, 'name' => 'Clientes']])->assertJsonPath('meta.next_page', 2);

    expect(json_encode(Tenant::query()->find($this->tenant->id)->settings))->not->toContain('mailrelay-secret');
});

it('validates the account before calling Bridge', function () {
    Http::fake();
    $url = '/api/communications/bridge/email-profiles';
    ($this->api)()->postJson($url, ['account_host' => 'mailrelay.example.com'])
        ->assertUnprocessable()->assertJsonValidationErrors(['account_host', 'name', 'api_key', 'from_email']);
    ($this->api)()->patchJson($url.'/'.EMAIL_ACCOUNT, ['account_host' => 'otra.ipzmarketing.com'])
        ->assertUnprocessable()->assertJsonValidationErrors(['account_host']);
    Http::assertNothingSent();
});

it('explains what Bridge refuses', function (int $status, int $expected, string $message) {
    Http::fake([EMAIL_BRIDGE.'/email-profiles' => Http::response(['error' => ['code' => 'X', 'message' => 'Detalle de Bridge']], $status)]);

    $response = ($this->api)()->postJson('/api/communications/bridge/email-profiles', $this->body)->assertStatus($expected);
    expect($response->json('message'))->toContain($message);
})->with([
    'rejected key' => [401, 422, 'Bridge rechazó la clave API'],
    'missing permission' => [403, 422, 'email-profiles:write'],
    'account already used' => [409, 409, 'Detalle de Bridge'],
    'invalid data' => [422, 422, 'Detalle de Bridge'],
    'rate limit' => [429, 503, 'demasiadas solicitudes'],
]);

it('keeps SMTP as the channel until the company chooses, and checks the sender in Bridge', function () {
    $url = '/api/communications/bridge/email-channel';
    Http::fake([
        EMAIL_BRIDGE.'/smtp-profiles' => Http::response(['items' => [$this->smtp]]),
        EMAIL_BRIDGE.'/email-profiles' => Http::sequence()
            ->push(['items' => [$this->account]])
            ->push(['items' => [[...$this->account, 'active' => false]]])
            ->push(['items' => [[...$this->account, 'marketing_enabled' => false]]]),
    ]);

    ($this->api)()->getJson($url)->assertOk()->assertExactJson(['data' => ['provider' => 'smtp', 'profile_id' => null]]);
    ($this->api)()->putJson($url, ['provider' => 'sendgrid'])->assertUnprocessable()->assertJsonValidationErrors(['provider']);
    ($this->api)()->putJson($url, ['provider' => 'mailrelay'])->assertUnprocessable()->assertJsonValidationErrors(['profile_id']);

    ($this->api)()->putJson($url, ['provider' => 'smtp', 'profile_id' => EMAIL_SMTP])->assertOk();
    // A sender of the other channel is not valid.
    ($this->api)()->putJson($url, ['provider' => 'smtp', 'profile_id' => EMAIL_ACCOUNT])->assertUnprocessable()->assertJsonValidationErrors(['profile_id']);

    $choice = ['provider' => 'mailrelay', 'profile_id' => EMAIL_ACCOUNT];
    ($this->api)()->putJson($url, $choice)->assertOk()->assertExactJson(['data' => $choice]);
    ($this->api)()->putJson($url, $choice)->assertUnprocessable()->assertJsonPath('errors.profile_id.0', 'Ese remitente está inactivo. Actívalo antes de elegirlo.');
    ($this->api)()->putJson($url, $choice)->assertUnprocessable()->assertJsonValidationErrors(['profile_id']);
    ($this->api)()->getJson($url)->assertExactJson(['data' => $choice]);

    // The rest of the settings stay, and other companies keep their own choice.
    expect(Tenant::query()->find($this->tenant->id)->settings['bridge']['api_key'])->toBe('ah_live_good_key_1234');
    $other = createTenant(['slug' => 'otra', 'plan' => 'growth']);
    actingInTenant(ownerOf($other), $other)->getJson($url)->assertExactJson(['data' => ['provider' => 'smtp', 'profile_id' => null]]);
});

it('lets members see the channel but not change it', function () {
    Http::fake();
    $member = memberOf($this->tenant);
    actingInTenant($member, $this->tenant)->getJson('/api/communications/bridge/email-channel')->assertOk();
    actingInTenant($member, $this->tenant)->putJson('/api/communications/bridge/email-channel', ['provider' => 'smtp'])->assertForbidden();
    actingInTenant($member, $this->tenant)->postJson('/api/communications/bridge/email-profiles', [])->assertForbidden();
    actingInTenant($member, $this->tenant)->postJson('/api/communications/bridge/email-profiles/'.EMAIL_ACCOUNT.'/verify')->assertForbidden();
    Http::assertNothingSent();
});

it('drops the default sender, but not the channel, when the Bridge key changes', function () {
    Http::fake([EMAIL_BRIDGE.'/numbers' => Http::response(['items' => []])]);
    EmailChannel::save($this->tenant, new EmailChannel('mailrelay', EMAIL_ACCOUNT));
    Sanctum::actingAs(User::factory()->superadmin()->create());
    $url = "/api/admin/tenants/{$this->tenant->id}/bridge";
    $channel = fn () => EmailChannel::of(Tenant::query()->find($this->tenant->id))->toArray();

    $this->putJson($url, ['api_key' => 'ah_live_good_key_1234'])->assertOk();
    expect($channel())->toBe(['provider' => 'mailrelay', 'profile_id' => EMAIL_ACCOUNT]);
    $this->putJson($url, ['api_key' => 'ah_live_other_key_9999'])->assertOk();
    expect($channel())->toBe(['provider' => 'mailrelay', 'profile_id' => null]);
});
