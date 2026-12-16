<?php

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;

const BRIDGE = 'https://bridge.avantu.tech/api/v1';

beforeEach(function () {
    Sleep::fake();
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    $this->admin = function () {
        Sanctum::actingAs(User::factory()->superadmin()->create());

        return $this;
    };
    $this->profile = [
        'id' => '0f8e7a1c-1111-4b2a-9c3d-123456789abc', 'name' => 'Ventas', 'host' => 'smtp.example.com', 'port' => 587,
        'username' => 'ventas@example.com', 'from_email' => 'ventas@example.com', 'from_name' => 'Holanda', 'active' => true,
        'verification_status' => 'unverified', 'verification_error' => null,
    ];
});

function fakeBridge(array $extra = []): void
{
    Http::fake([
        ...$extra,
        BRIDGE.'/numbers' => fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer ah_live_good_key_1234')
            // Shape seen on the Bridge sandbox (2026-12-16): the line name comes as `label`.
            ? Http::response(['items' => [['phone_number_id' => '1098765', 'display_phone_number' => '+57 300 000 0000', 'label' => 'Holanda Pets', 'status' => 'active', 'crm_calls_enabled' => false]]])
            : Http::response(['message' => 'invalid key'], 401),
    ]);
}

function connectBridge(object $test): void
{
    ($test->admin)()->putJson("/api/admin/tenants/{$test->tenant->id}/bridge", ['api_key' => 'ah_live_good_key_1234'])->assertOk();
}

it('lets the superadmin save the API key only after Bridge accepts it, and never returns it', function () {
    fakeBridge();
    $url = "/api/admin/tenants/{$this->tenant->id}/bridge";
    ($this->api)()->getJson('/api/communications/bridge')->assertOk()->assertJsonPath('data.configured', false);

    ($this->admin)()->putJson($url, ['api_key' => 'ah_live_wrong'])
        ->assertUnprocessable()->assertJsonPath('message', 'Bridge rechazó la clave API. Revisa que esté completa y activa.');
    ($this->admin)()->getJson($url)->assertOk()->assertJsonPath('data.configured', false);

    $response = ($this->admin)()->putJson($url, ['api_key' => 'ah_live_good_key_1234'])->assertOk()
        ->assertJsonPath('data.configured', true)
        ->assertJsonPath('data.key_hint', '…1234')
        ->assertJsonPath('data.numbers.0', ['id' => '1098765', 'phone' => '+57 300 000 0000', 'name' => 'Holanda Pets', 'calls_enabled' => false]);
    expect($response->getContent())->not->toContain('ah_live_good_key_1234');
    expect(($this->admin)()->getJson($url)->getContent())->not->toContain('ah_live_good_key_1234');
    ($this->api)()->getJson('/api/communications/bridge')->assertJsonPath('data.configured', true)->assertJsonPath('data.key_hint', '…1234');
    expect(($this->api)()->getJson('/api/communications/bridge')->getContent())->not->toContain('ah_live_good_key_1234');

    // Stored encrypted with the rest of the tenant settings.
    $raw = DB::table('tenants')->where('id', $this->tenant->id)->value('settings');
    expect($raw)->not->toContain('ah_live_good_key_1234');
    expect(Tenant::query()->find($this->tenant->id)->settings['bridge']['api_key'])->toBe('ah_live_good_key_1234');

    ($this->api)()->getJson('/api/communications/bridge/numbers')->assertOk()->assertJsonPath('data.0.id', '1098765');
    ($this->admin)()->deleteJson($url)->assertOk()->assertJsonPath('data.configured', false);
    ($this->api)()->getJson('/api/communications/bridge/numbers')->assertUnprocessable()
        ->assertJsonPath('message', 'Primero conecta la empresa con Bridge.');
});

it('manages SMTP profiles in Bridge without storing passwords', function () {
    fakeBridge([
        BRIDGE.'/smtp-profiles/*/verify' => Http::response(['item' => [...$this->profile, 'verification_status' => 'queued']], 202),
        BRIDGE.'/smtp-profiles/*' => Http::response(['item' => [...$this->profile, 'active' => false]]),
        BRIDGE.'/smtp-profiles' => fn (HttpRequest $request) => $request->method() === 'POST'
            ? Http::response(['item' => [...$this->profile, 'password' => 'should-not-leak', 'extra' => 'x']], 201)
            : Http::response(['items' => [$this->profile]]),
    ]);
    connectBridge($this);

    ($this->api)()->getJson('/api/communications/bridge/smtp-profiles')->assertOk()->assertJsonPath('data.0.name', 'Ventas');

    ($this->api)()->postJson('/api/communications/bridge/smtp-profiles', ['name' => 'Ventas', 'host' => 'smtp.example.com', 'port' => 25])
        ->assertUnprocessable()->assertJsonValidationErrors(['port', 'username', 'password', 'from_email']);
    $created = ($this->api)()->postJson('/api/communications/bridge/smtp-profiles', [
        'name' => 'Ventas', 'host' => 'smtp.example.com', 'port' => 587, 'username' => 'ventas@example.com',
        'password' => 'app-password', 'from_email' => 'ventas@example.com', 'from_name' => 'Holanda',
    ])->assertCreated();
    expect($created->json('data'))->not->toHaveKeys(['password', 'extra']);

    // A blank password is not sent, so Bridge keeps the saved one.
    ($this->api)()->patchJson("/api/communications/bridge/smtp-profiles/{$this->profile['id']}", ['active' => false, 'password' => ''])
        ->assertOk()->assertJsonPath('data.active', false);
    ($this->api)()->postJson("/api/communications/bridge/smtp-profiles/{$this->profile['id']}/verify")
        ->assertStatus(202)->assertJsonPath('data.verification_status', 'queued');

    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && $request->url() === BRIDGE.'/smtp-profiles'
        && $request['password'] === 'app-password' && $request->hasHeader('Authorization', 'Bearer ah_live_good_key_1234'));
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PATCH' && $request->data() === ['active' => false]);
    expect(json_encode(Tenant::query()->find($this->tenant->id)->settings))->not->toContain('app-password');
});

it('passes on Bridge validation errors and retries reads after a rate limit', function () {
    fakeBridge([
        BRIDGE.'/smtp-profiles' => Http::sequence()
            ->push(['message' => 'slow down'], 429, ['Retry-After' => '2'])
            ->push(['items' => []])
            ->push(['message' => 'Datos inválidos', 'errors' => ['from_email' => ['El dominio no coincide.']]], 422),
    ]);
    connectBridge($this);

    ($this->api)()->getJson('/api/communications/bridge/smtp-profiles')->assertOk()->assertJsonPath('data', []);
    Sleep::assertSlept(fn ($duration) => $duration->totalSeconds === 2.0);

    ($this->api)()->postJson('/api/communications/bridge/smtp-profiles', [
        'name' => 'Ventas', 'host' => 'smtp.example.com', 'port' => 465, 'username' => 'u', 'password' => 'p', 'from_email' => 'a@b.co',
    ])->assertUnprocessable()
        ->assertJsonPath('message', 'Bridge rechazó los datos. (Datos inválidos)')
        ->assertJsonPath('errors.from_email.0', 'El dominio no coincide.');
});

it('does not retry writes when Bridge fails', function () {
    fakeBridge([BRIDGE.'/smtp-profiles' => Http::response('', 500)]);
    connectBridge($this);

    ($this->api)()->postJson('/api/communications/bridge/smtp-profiles', [
        'name' => 'Ventas', 'host' => 'smtp.example.com', 'port' => 465, 'username' => 'u', 'password' => 'p', 'from_email' => 'a@b.co',
    ])->assertStatus(502);
    Http::assertSentCount(2); // the key check and one POST
});

it('keeps the key in the superadmin panel only, each tenant on its own key', function () {
    fakeBridge([BRIDGE.'/smtp-profiles' => Http::response(['items' => []])]);
    connectBridge($this);

    $other = createTenant(['slug' => 'otra', 'plan' => 'growth']);
    actingInTenant(ownerOf($other), $other)->getJson('/api/communications/bridge')->assertOk()->assertJsonPath('data.configured', false);
    actingInTenant(ownerOf($other), $other)->getJson('/api/communications/bridge/smtp-profiles')->assertUnprocessable();

    // Not even the company owner can set or remove the key: only the platform administrator.
    ($this->api)()->putJson('/api/communications/bridge', ['api_key' => 'ah_live_good_key_1234'])->assertStatus(405);
    ($this->api)()->deleteJson('/api/communications/bridge')->assertStatus(405);
    ($this->api)()->putJson("/api/admin/tenants/{$this->tenant->id}/bridge", ['api_key' => 'ah_live_good_key_1234'])->assertForbidden();
    ($this->api)()->deleteJson("/api/admin/tenants/{$this->tenant->id}/bridge")->assertForbidden();

    $member = memberOf($this->tenant);
    actingInTenant($member, $this->tenant)->getJson('/api/communications/bridge')->assertOk();
    actingInTenant($member, $this->tenant)->postJson('/api/communications/bridge/smtp-profiles', [])->assertForbidden();
});
