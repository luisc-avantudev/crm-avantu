<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Identity\Permissions;
use App\Domain\Tenancy\Models\Tenant;

it('guides a new tenant through its steps until it is complete', function () {
    $tenant = createTenant(['plan' => 'growth']);
    $owner = ownerOf($tenant);

    $checklist = actingInTenant($owner, $tenant)->getJson('/api/onboarding')->assertOk()
        ->assertJsonPath('data.completed', false)
        ->assertJsonPath('data.industry_pack', null)
        ->json('data');
    expect(array_column($checklist['steps'], 'key'))->toBe(['company', 'industry_pack', 'team', 'accounts', 'catalog', 'channel', 'journeys', 'security', 'billing'])
        ->and(array_column($checklist['available_packs'], 'key'))->toBe(['retail-general', 'retail-mascotas']);

    actingInTenant($owner, $tenant)->getJson('/api/tenant')->assertJsonPath('data.onboarding_pending', true);

    // The owner picks the pack; a second pack is refused.
    actingInTenant($owner, $tenant)->postJson('/api/onboarding/industry-pack', ['industry_pack' => 'retail-mascotas'])->assertOk()
        ->assertJsonPath('data.industry_pack', 'retail-mascotas')
        ->assertJsonPath('data.available_packs', []);
    actingInTenant($owner, $tenant)->postJson('/api/onboarding/industry-pack', ['industry_pack' => 'retail-general'])->assertUnprocessable();

    // Steps done from their own screens count without coming back.
    asTenant($tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Ana']));
    actingInTenant($owner, $tenant)->putJson('/api/billing', ['billing_name' => 'Mascotas SAS', 'billing_email' => 'pagos@mascotas.test'])->assertOk();
    actingInTenant($owner, $tenant)->postJson('/api/onboarding/steps/company/confirm')->assertOk();

    $steps = collect(actingInTenant($owner, $tenant)->getJson('/api/onboarding')->json('data.steps'))->keyBy('key');
    expect($steps['company']['done'])->toBeTrue()
        ->and($steps['industry_pack']['done'])->toBeTrue()
        ->and($steps['accounts']['done'])->toBeTrue()
        ->and($steps['billing']['done'])->toBeTrue()
        ->and($steps['team']['done'])->toBeFalse()
        ->and($steps['channel']['done'])->toBeFalse();

    // Bridge is a message channel too, without the gateway.
    $settings = $tenant->refresh()->settings;
    $tenant->update(['settings' => [...($settings ?? []), 'bridge' => ['api_key' => 'ah_live_good_key_1234']]]);
    expect(collect(actingInTenant($owner, $tenant)->getJson('/api/onboarding')->json('data.steps'))->keyBy('key')['channel']['done'])->toBeTrue();
    $tenant->update(['settings' => $settings]);

    foreach (['team', 'catalog', 'channel', 'journeys'] as $step) {
        actingInTenant($owner, $tenant)->postJson("/api/onboarding/steps/{$step}/skip")->assertOk()->assertJsonPath('data.completed', false);
    }
    actingInTenant($owner, $tenant)->postJson('/api/onboarding/steps/security/skip')->assertOk()
        ->assertJsonPath('data.completed', true)
        ->assertJsonPath('data.percent', 100);

    expect($tenant->refresh()->onboarding_completed_at)->not->toBeNull()
        ->and($tenant->created_at->diffInMinutes($tenant->onboarding_completed_at))->toBeLessThan(60);
    actingInTenant($owner, $tenant)->getJson('/api/tenant')->assertJsonPath('data.onboarding_pending', false);
});

it('shows module steps only for the modules of the plan and can be closed early', function () {
    $tenant = createTenant(['plan' => 'enterprise']);
    $owner = ownerOf($tenant);

    $keys = array_column(actingInTenant($owner, $tenant)->getJson('/api/onboarding')->json('data.steps'), 'key');
    expect($keys)->toContain('sales', 'channel');

    actingInTenant($owner, $tenant)->postJson('/api/onboarding/steps/unknown/skip')->assertNotFound();
    actingInTenant($owner, $tenant)->postJson('/api/onboarding/steps/team/confirm')->assertNotFound();
    actingInTenant($owner, $tenant)->postJson('/api/onboarding/finish')->assertOk()->assertJsonPath('data.completed', true);
});

it('is only for who manages the settings, inside the tenant', function () {
    $tenant = createTenant();
    $other = createTenant();
    $member = memberOf($tenant, Permissions::ROLE_MEMBER);

    actingInTenant($member, $tenant)->getJson('/api/onboarding')->assertForbidden();
    actingInTenant($member, $tenant)->getJson('/api/tenant')->assertJsonPath('data.onboarding_pending', false)->assertJsonPath('data.billing', null);
    actingInTenant(ownerOf($tenant), $other)->getJson('/api/onboarding')->assertForbidden();

    actingInTenant(ownerOf($other), $other)->postJson('/api/onboarding/finish')->assertOk();
    expect($tenant->refresh()->onboarding_completed_at)->toBeNull()
        ->and(Tenant::query()->whereKey($other->id)->value('onboarding_completed_at'))->not->toBeNull();
});
