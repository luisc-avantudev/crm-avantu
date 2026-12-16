<?php

beforeEach(function () {
    $this->tenant = createTenant(['slug' => 'pets']);
    $this->api = fn () => actingInTenant(ownerOf($this->tenant), $this->tenant);
    $this->account = ($this->api)()->postJson('/api/accounts', ['type' => 'person', 'name' => 'Ana Pérez'])->assertCreated()->json('data.id');
    $this->contact = ($this->api)()->postJson("/api/accounts/{$this->account}/contacts", ['first_name' => 'Ana', 'email' => 'ana@example.com', 'phone' => '3001112233'])->assertCreated()->json('data.id');
    $this->url = "/api/accounts/{$this->account}/contacts/{$this->contact}/preferences";
});

it('grants consent for several channels at once, one row per channel', function () {
    ($this->api)()->putJson($this->url, [
        'channels' => ['email', 'whatsapp'], 'consent_status' => 'granted', 'consent_source' => 'Formulario web', 'legal_basis' => 'Autorización Ley 1581',
    ])->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.channel', 'email')->assertJsonPath('data.1.channel', 'whatsapp');

    $rows = collect(($this->api)()->getJson($this->url)->json('data'))->keyBy('channel');
    expect($rows->keys()->all())->toBe(['email', 'whatsapp'])
        ->and($rows['email']['is_allowed'])->toBeTrue()
        ->and($rows['whatsapp']['consent_status'])->toBe('granted')
        ->and($rows['whatsapp']['legal_basis'])->toBe('Autorización Ley 1581');
});

it('withdraws only the channels listed and keeps the rest', function () {
    ($this->api)()->putJson($this->url, [
        'channels' => ['email', 'sms', 'whatsapp'], 'consent_status' => 'granted', 'consent_source' => 'Caja', 'legal_basis' => 'Autorización expresa',
    ])->assertOk();
    ($this->api)()->putJson($this->url, ['channels' => ['sms'], 'consent_status' => 'withdrawn'])->assertOk();

    $rows = collect(($this->api)()->getJson($this->url)->json('data'))->keyBy('channel');
    expect($rows['sms']['is_allowed'])->toBeFalse()
        ->and($rows['sms']['consent_status'])->toBe('withdrawn')
        ->and($rows['email']['is_allowed'])->toBeTrue()
        ->and($rows['whatsapp']['is_allowed'])->toBeTrue();
});

it('saves nothing when one channel cannot be granted', function () {
    ($this->api)()->putJson($this->url, ['channel' => 'email', 'consent_status' => 'granted', 'consent_source' => 'Caja', 'legal_basis' => 'Autorización expresa'])->assertSuccessful();
    // WhatsApp has no source/basis yet; email does. The whole batch must fail.
    ($this->api)()->putJson($this->url, ['channels' => ['email', 'whatsapp'], 'consent_status' => 'granted'])->assertUnprocessable()->assertJsonValidationErrors('consent_source');

    expect(collect(($this->api)()->getJson($this->url)->json('data'))->pluck('channel')->all())->toBe(['email']);
});

it('validates the channel list', function () {
    ($this->api)()->putJson($this->url, ['consent_status' => 'granted'])->assertUnprocessable()->assertJsonValidationErrors(['channel', 'channels']);
    ($this->api)()->putJson($this->url, ['channels' => [], 'consent_status' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('channels');
    ($this->api)()->putJson($this->url, ['channels' => ['fax'], 'consent_status' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('channels.0');
    ($this->api)()->putJson($this->url, ['channels' => ['email', 'email'], 'consent_status' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('channels.0');
});

it('still accepts a single channel and returns one preference', function () {
    ($this->api)()->putJson($this->url, ['channel' => 'phone', 'consent_status' => 'withdrawn'])
        ->assertSuccessful()->assertJsonPath('data.channel', 'phone')->assertJsonPath('data.is_allowed', false);
});
