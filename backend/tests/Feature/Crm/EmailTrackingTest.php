<?php

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

const TRACKING_BRIDGE = 'https://bridge.avantu.tech/api/v1/email-tracking-settings';
const TRACKING_URL = '/api/communications/bridge/email-tracking';

beforeEach(function () {
    Sleep::fake();
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth', 'settings' => ['bridge' => ['api_key' => 'ah_live_good_key_1234']]]);
    $this->api = fn () => actingInTenant(ownerOf($this->tenant), $this->tenant);
    $this->settings = ['opens' => true, 'clicks' => false, 'window_days' => 30, 'revision' => 4];
});

it('reads and saves the tracking preferences in Bridge with the revision that was read', function () {
    Http::fake([TRACKING_BRIDGE => fn (HttpRequest $request) => Http::response(['item' => $request->method() === 'PATCH'
        ? [...$request->data(), 'revision' => 5] : [...$this->settings, 'extra' => 'x']])]);

    ($this->api)()->getJson(TRACKING_URL)->assertOk()->assertExactJson(['data' => $this->settings]);
    ($this->api)()->patchJson(TRACKING_URL, ['opens' => true, 'clicks' => true, 'window_days' => 60, 'revision' => 4])->assertOk()
        ->assertExactJson(['data' => ['opens' => true, 'clicks' => true, 'window_days' => 60, 'revision' => 5]]);
    Http::assertSent(fn (HttpRequest $request) => $request->method() === 'PATCH'
        && $request->data() === ['opens' => true, 'clicks' => true, 'window_days' => 60, 'revision' => 4]);
});

it('validates the preferences and only lets managers change them', function () {
    Http::fake([TRACKING_BRIDGE => Http::response(['item' => $this->settings])]);
    ($this->api)()->patchJson(TRACKING_URL, ['opens' => 'x', 'window_days' => 10])
        ->assertUnprocessable()->assertJsonValidationErrors(['opens', 'clicks', 'window_days', 'revision']);
    $member = memberOf($this->tenant);
    actingInTenant($member, $this->tenant)->getJson(TRACKING_URL)->assertOk();
    actingInTenant($member, $this->tenant)->patchJson(TRACKING_URL, $this->settings)->assertForbidden();
    Http::assertNotSent(fn (HttpRequest $request) => $request->method() === 'PATCH');
});

it('explains what Bridge refuses', function (int $status, int $expected, string $message) {
    Http::fake([TRACKING_BRIDGE => Http::response(['error' => ['code' => 'X', 'message' => 'Detalle']], $status)]);
    $response = ($this->api)()->patchJson(TRACKING_URL, $this->settings)->assertStatus($expected);
    expect($response->json('message'))->toContain($message);
})->with([
    'stale revision' => [409, 409, 'Alguien cambió estas preferencias'],
    'missing permission' => [403, 422, 'email-tracking:write'],
]);
