<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Identity\Permissions;
use App\Domain\Loyalty\Models\LoyaltyEvent;
use App\Domain\Loyalty\Models\LoyaltyMovement;
use App\Domain\Loyalty\Models\LoyaltyReward;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth', 'features' => ['loyalty' => true]]);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    $this->account = asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Luisa Pérez', 'document_number' => '1020304567']))->id;
    $this->record = fn (array $body) => ($this->api)()->postJson("/api/accounts/{$this->account}/points", $body);
    $this->balance = fn () => asTenant($this->tenant, fn () => LoyaltyMovement::balanceOf($this->account));

    // The invoice as GET /invoices returns it (docs/integrations/esuite.md).
    $this->invoice = fn (array $receipt = [], array $data = []) => ['success' => true, 'data' => [
        'esuite_invoice_id' => 77, 'prefijo' => 'FE', 'consecutivo' => 1001, 'numero_factura' => 'FE1001',
        'recibo' => [
            'fecha' => '2026-12-20 10:30:00', 'tercero' => ['nombre' => 'Luisa Pérez', 'identificacion' => '1.020.304.567'],
            'lineas' => [['codigo' => '500', 'descripcion' => 'Alimento', 'cantidad' => 1, 'valorunidad' => 83000, 'valortotal' => 83000]],
            'total' => 83000, ...$receipt,
        ], ...$data,
    ]];
    $this->token = fn () => ($this->api)()->postJson('/api/loyalty/settings/rotate-webhook-token')->assertOk()->json('data.webhook_token');
    $this->send = fn (array $payload, string $token) => $this->postJson('/api/webhooks/esuite/pets', $payload, ['X-Webhook-Token' => $token]);
});

it('records points by hand and never redeems more than the balance', function () {
    ($this->record)(['type' => 'earn', 'points' => 40, 'purchase_amount' => 200000, 'invoice_number' => ' fe-9 ', 'note' => 'Compra en tienda'])
        ->assertCreated()->assertJsonPath('balance', 40)->assertJsonPath('data.actor', $this->owner->name)->assertJsonPath('data.invoice_number', 'FE-9');
    // The same invoice does not earn twice.
    ($this->record)(['type' => 'earn', 'points' => 40, 'invoice_number' => 'FE-9'])->assertUnprocessable()->assertJsonValidationErrors('invoice_number');
    // Below the minimum, and above the balance.
    ($this->record)(['type' => 'redeem', 'points' => 29])->assertUnprocessable()->assertJsonValidationErrors('points');
    ($this->record)(['type' => 'redeem', 'points' => 41])->assertUnprocessable()->assertJsonPath('errors.points.0', 'El cliente tiene 40 puntos: no alcanzan para descontar 41.');
    ($this->record)(['type' => 'redeem', 'points' => 30])->assertCreated()->assertJsonPath('balance', 10);

    // A correction can go either way, says why and never leaves a negative balance.
    ($this->record)(['type' => 'adjust', 'points' => -4])->assertUnprocessable()->assertJsonValidationErrors('note');
    ($this->record)(['type' => 'adjust', 'points' => -11, 'note' => 'Error'])->assertUnprocessable()->assertJsonValidationErrors('points');
    ($this->record)(['type' => 'adjust', 'points' => -4, 'note' => 'Se digitó mal'])->assertCreated()->assertJsonPath('balance', 6);
    ($this->record)(['type' => 'earn', 'points' => -5])->assertUnprocessable();

    ($this->api)()->getJson("/api/accounts/{$this->account}/points")->assertOk()
        ->assertJsonPath('balance', 6)->assertJsonPath('data.*.points', [-4, -30, 40])
        ->assertJsonPath('rule.amount_per_point', 5000)->assertJsonPath('rule.min_redeem_points', 30);
    ($this->api)()->getJson('/api/loyalty/movements')->assertOk()
        ->assertJsonPath('summary', ['earned' => 40, 'redeemed' => 30, 'balance' => 6])->assertJsonPath('data.0.account_name', 'Luisa Pérez');
});

it('redeems a reward for its points', function () {
    ($this->api)()->postJson('/api/loyalty/rewards', ['name' => 'Pouch', 'points' => 20, 'is_active' => true])->assertUnprocessable()->assertJsonValidationErrors('points');
    $reward = ($this->api)()->postJson('/api/loyalty/rewards', ['name' => 'Pouch', 'points' => 30, 'value' => 3000, 'is_active' => true])->assertCreated()->json('data.id');
    ($this->record)(['type' => 'earn', 'points' => 65])->assertCreated();
    // The reward decides the points, whatever the request says.
    ($this->record)(['type' => 'redeem', 'reward_id' => $reward, 'points' => 1])->assertCreated()
        ->assertJsonPath('data.points', -30)->assertJsonPath('data.reward_name', 'Pouch')->assertJsonPath('balance', 35);
    ($this->api)()->patchJson("/api/loyalty/rewards/{$reward}", ['name' => 'Pouch', 'points' => 30, 'is_active' => false])->assertOk();
    ($this->record)(['type' => 'redeem', 'reward_id' => $reward])->assertUnprocessable()->assertJsonValidationErrors('reward_id');
});

it('earns points from an eSuite invoice once', function () {
    $token = ($this->token)();
    ($this->send)(($this->invoice)(), $token)->assertAccepted()->assertJsonPath('status', 'processed');
    expect(($this->balance)())->toBe(16); // 83,000 / 5,000 = 16.6
    ($this->send)(($this->invoice)(), $token)->assertAccepted()->assertJsonPath('status', 'duplicate');
    expect(($this->balance)())->toBe(16);

    asTenant($this->tenant, function () {
        $movement = LoyaltyMovement::query()->sole();
        expect($movement->source)->toBe('esuite')->and($movement->invoice_number)->toBe('FE1001')
            ->and($movement->purchase_amount)->toBe('83000.00')->and($movement->occurred_at->toIso8601String())->toBe('2026-12-20T15:30:00+00:00')
            ->and(LoyaltyEvent::query()->count())->toBe(2);
    });
    // An invoice typed by hand first is not counted again.
    ($this->record)(['type' => 'earn', 'points' => 5, 'invoice_number' => 'FE1002'])->assertCreated();
    ($this->send)(($this->invoice)([], ['numero_factura' => 'FE1002']), $token)->assertJsonPath('status', 'duplicate');
    expect(($this->balance)())->toBe(21);
});

it('uses the rule of the company', function () {
    ($this->api)()->putJson('/api/loyalty/settings', ['amount_per_point' => 1000, 'min_redeem_points' => 10])->assertOk();
    $token = ($this->token)();
    ($this->api)()->getJson('/api/loyalty/settings')->assertJsonPath('data.amount_per_point', 1000)->assertJsonPath('data.webhook_token', $token);
    ($this->send)(($this->invoice)(), $token)->assertJsonPath('status', 'processed');
    expect(($this->balance)())->toBe(83);
});

it('redeems the rewards given in an invoice, and leaves for review what the balance does not cover', function () {
    asTenant($this->tenant, fn () => LoyaltyReward::query()->create(['name' => 'Pouch', 'points' => 30, 'product_code' => 'PREMIO1']));
    $token = ($this->token)();
    $lines = fn (float $charged) => ['lineas' => [
        ['codigo' => '500', 'cantidad' => 1, 'valortotal' => 83000], ['codigo' => 'PREMIO1', 'cantidad' => 1, 'valortotal' => $charged],
    ]];

    // The points of the same purchase do not pay for the reward, but the purchase does earn.
    $event = ($this->send)(($this->invoice)($lines(0)), $token)->assertJsonPath('status', 'review')->json('event_id');
    expect(($this->balance)())->toBe(16);

    ($this->record)(['type' => 'adjust', 'points' => 20, 'note' => 'Saldo de Leal'])->assertCreated();
    ($this->api)()->postJson("/api/loyalty/events/{$event}/retry")->assertOk()->assertJsonPath('data.status', 'processed');
    expect(($this->balance)())->toBe(6);
    ($this->api)()->postJson("/api/loyalty/events/{$event}/retry")->assertConflict();

    // Sold, not given: it only earns.
    ($this->send)(($this->invoice)([...$lines(3000), 'total' => 86000], ['numero_factura' => 'FE1003']), $token)->assertJsonPath('status', 'processed');
    expect(($this->balance)())->toBe(23);
});

it('keeps what it cannot use, as it came', function () {
    $token = ($this->token)();
    $this->call('POST', '/api/webhooks/esuite/pets', server: ['HTTP_X_WEBHOOK_TOKEN' => $token], content: "{\"otra\": \"cosa\xF1\"}")
        ->assertAccepted()->assertJsonPath('status', 'review');
    asTenant($this->tenant, fn () => expect(LoyaltyEvent::query()->sole()->payload)->toBe('{"otra": "cosañ"}'));

    ($this->send)(($this->invoice)(['tercero' => ['identificacion' => '222222222222']], ['numero_factura' => 'A']), $token)->assertJsonPath('status', 'ignored');
    ($this->send)(($this->invoice)(['total' => 4999], ['numero_factura' => 'B']), $token)->assertJsonPath('status', 'ignored');
    ($this->send)(($this->invoice)([], ['numero_factura' => 'C', 'anulada' => true]), $token)->assertJsonPath('status', 'ignored');
    ($this->send)(($this->invoice)(['total' => -83000], ['numero_factura' => 'D']), $token)->assertJsonPath('status', 'review');
    $event = ($this->send)(($this->invoice)(['tercero' => ['identificacion' => '999']], ['numero_factura' => 'E']), $token)->assertJsonPath('status', 'unmatched')->json('event_id');
    expect(($this->balance)())->toBe(0);

    // Once the account exists, the event is tried again.
    $other = asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Nuevo', 'document_number' => '999']))->id;
    ($this->api)()->postJson("/api/loyalty/events/{$event}/retry")->assertOk()->assertJsonPath('data.movements.0.account_name', 'Nuevo');
    expect(asTenant($this->tenant, fn () => LoyaltyMovement::balanceOf($other)))->toBe(16);

    // Voided after earning: a person decides.
    ($this->send)(($this->invoice)([], ['numero_factura' => 'E', 'estado' => 'ANULADA']), $token)->assertJsonPath('status', 'review');
});

it('only takes events with the token of that company', function () {
    $this->postJson('/api/webhooks/esuite/pets', ($this->invoice)())->assertUnauthorized();
    $token = ($this->token)();
    ($this->send)(($this->invoice)(), 'es_otro')->assertUnauthorized();
    $this->postJson('/api/webhooks/esuite/no-existe', [], ['X-Webhook-Token' => $token])->assertUnauthorized();
    $this->postJson('/api/webhooks/esuite/pets?token='.$token, ($this->invoice)())->assertAccepted();
    $this->postJson('/api/webhooks/esuite/pets', ($this->invoice)(), ['Authorization' => 'Bearer '.$token])->assertAccepted();
    // A new token replaces the previous one.
    ($this->token)();
    ($this->send)(($this->invoice)(), $token)->assertUnauthorized();
});

it('follows the permissions and the module', function () {
    ($this->record)(['type' => 'earn', 'points' => 5])->assertCreated();
    ($this->token)();
    $member = memberOf($this->tenant);
    actingInTenant($member, $this->tenant)->getJson("/api/accounts/{$this->account}/points")->assertOk()->assertJsonPath('balance', 5);
    actingInTenant($member, $this->tenant)->postJson("/api/accounts/{$this->account}/points", ['type' => 'earn', 'points' => 5])->assertForbidden();
    actingInTenant($member, $this->tenant)->getJson('/api/loyalty/settings')->assertOk()->assertJsonPath('data.webhook_token', null);
    actingInTenant($member, $this->tenant)->getJson('/api/loyalty/events')->assertForbidden();
    // An administrator records points but does not change the rule or the rewards.
    $admin = memberOf($this->tenant, Permissions::ROLE_ADMIN);
    actingInTenant($admin, $this->tenant)->postJson("/api/accounts/{$this->account}/points", ['type' => 'earn', 'points' => 5])->assertCreated();
    actingInTenant($admin, $this->tenant)->putJson('/api/loyalty/settings', ['amount_per_point' => 1, 'min_redeem_points' => 1])->assertForbidden();

    $off = createTenant(['plan' => 'enterprise']);
    actingInTenant(ownerOf($off), $off)->getJson('/api/loyalty/movements')->assertNotFound();
});

it('keeps each company apart', function () {
    ($this->record)(['type' => 'earn', 'points' => 50])->assertCreated();
    $reward = asTenant($this->tenant, fn () => LoyaltyReward::query()->create(['name' => 'Pouch', 'points' => 30]))->id;
    $event = asTenant($this->tenant, fn () => LoyaltyEvent::query()->create(['payload' => '{}']))->id;
    $other = createTenant(['slug' => 'otra', 'features' => ['loyalty' => true]]);
    $api = fn () => actingInTenant(ownerOf($other), $other);
    $api()->getJson("/api/accounts/{$this->account}/points")->assertNotFound();
    $api()->postJson("/api/accounts/{$this->account}/points", ['type' => 'earn', 'points' => 5])->assertNotFound();
    $api()->patchJson("/api/loyalty/rewards/{$reward}", ['name' => 'X', 'points' => 30, 'is_active' => true])->assertNotFound();
    $api()->postJson("/api/loyalty/events/{$event}/retry")->assertNotFound();
    $api()->getJson('/api/loyalty/movements')->assertOk()->assertJsonPath('data', [])->assertJsonPath('summary.balance', 0);
    // Row level security too, without the model's scope.
    asTenant($other, function () {
        foreach (['loyalty_movements', 'loyalty_rewards', 'loyalty_events'] as $table) {
            expect(DB::table($table)->count())->toBe(0);
        }
    });
});

it('adds up the points of two accounts when they are merged', function () {
    ($this->record)(['type' => 'earn', 'points' => 20])->assertCreated();
    $duplicate = asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Luisa P.']))->id;
    ($this->api)()->postJson("/api/accounts/{$duplicate}/points", ['type' => 'earn', 'points' => 15])->assertCreated();
    ($this->api)()->postJson("/api/accounts/{$this->account}/merge", ['duplicate_account_id' => $duplicate])->assertOk();
    expect(($this->balance)())->toBe(35);
});
