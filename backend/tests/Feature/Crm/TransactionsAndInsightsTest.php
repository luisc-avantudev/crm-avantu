<?php

use App\Domain\Accounts\Actions\GenerateCommercialTasks;
use App\Domain\Identity\Permissions;
use App\Domain\Insights\Models\AccountProductCycle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
});

/** @return array<string, mixed> */
function petOrder(string $id, string $date, array $customer = [], array $item = []): array
{
    return [
        'external_id' => $id,
        'occurred_at' => $date,
        'channel' => 'web',
        'customer' => $customer + ['name' => 'Ana Pérez', 'document_type' => 'CC', 'document_number' => '1.020.300', 'email' => 'ana@example.com'],
        'items' => [$item + ['product_external_id' => 'P-1', 'product_name' => 'Croquetas 8 kg', 'brand' => 'Dogui', 'presentation' => '8 kg', 'quantity' => 1, 'unit_price' => 100000, 'list_price' => 100000, 'cycle_days' => 30, 'reminder_days' => 5]],
    ];
}

it('ingests orders idempotently and resolves the customer identity', function () {
    $orders = [petOrder('O-1', '2026-09-01'), petOrder('O-2', '2026-10-01', ['document_number' => '1020300', 'email' => null])];

    ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => $orders])
        ->assertOk()->assertJsonPath('meta.created', 2)->assertJsonPath('meta.unmatched', 0);
    ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => $orders])
        ->assertOk()->assertJsonPath('meta.created', 0)->assertJsonPath('meta.updated', 2);

    ($this->api)()->getJson('/api/accounts')->assertJsonCount(1, 'data');
    ($this->api)()->getJson('/api/orders')->assertJsonCount(2, 'data');
    ($this->api)()->getJson('/api/products')->assertJsonCount(1, 'data');
});

it('leaves an order unmatched when the identity is ambiguous and merges duplicates manually', function () {
    $a = ($this->api)()->postJson('/api/accounts', ['type' => 'person', 'name' => 'Ana', 'email' => 'ana@example.com'])->json('data.id');
    $b = ($this->api)()->postJson('/api/accounts', ['type' => 'person', 'name' => 'Ana P', 'phone' => '300 111 2233'])->json('data.id');

    ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'pos', 'orders' => [
        petOrder('X-1', '2026-10-01', ['document_number' => null, 'email' => 'ana@example.com', 'phone' => '3001112233']),
    ]])->assertOk()->assertJsonPath('meta.unmatched', 1);

    ($this->api)()->postJson("/api/accounts/{$a}/merge", ['duplicate_account_id' => $b])->assertOk();
    ($this->api)()->getJson('/api/accounts')->assertJsonCount(1, 'data')->assertJsonPath('data.0.phone', '300 111 2233');
});

it('estimates product cycles, scores and segments from purchase history', function () {
    Carbon::setTestNow('2026-12-01 12:00:00');
    $orders = [];
    foreach (['2026-08-01', '2026-08-31', '2026-09-30', '2026-10-30'] as $i => $date) {
        $orders[] = petOrder("O-{$i}", $date);
    }
    $orders[] = petOrder('B-1', '2026-11-20', ['name' => 'Bruno', 'document_number' => '999', 'email' => 'bruno@example.com']);
    ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => $orders])->assertOk();

    $cycles = asTenant($this->tenant, fn () => AccountProductCycle::query()->with('account')->get()->keyBy('account.name'));
    expect($cycles['Ana Pérez']->purchase_count)->toBe(4)
        ->and($cycles['Ana Pérez']->cycle_source)->toBe('history')
        ->and($cycles['Ana Pérez']->pattern)->toBe('regular')
        ->and($cycles['Ana Pérez']->next_estimated_at->toDateString())->toBe('2026-11-29')
        ->and($cycles['Ana Pérez']->reminder_at->toDateString())->toBe('2026-11-24')
        ->and($cycles['Bruno']->cycle_source)->toBe('product_default')
        ->and($cycles['Bruno']->next_estimated_at->toDateString())->toBe('2026-12-20');

    $scores = collect(($this->api)()->getJson('/api/insights/scores')->assertOk()->json('data'))->keyBy('account.name');
    expect((float) $scores['Ana Pérez']['churn_risk'])->toBeGreaterThan(0)
        ->and((float) $scores['Bruno']['churn_risk'])->toBe(0.0);

    ($this->api)()->postJson('/api/field-definitions', ['key' => 'pet_count', 'label' => 'Mascotas', 'type' => 'number'])->assertCreated();
    ($this->api)()->postJson('/api/field-definitions', ['key' => 'city', 'label' => 'Ciudad', 'type' => 'text'])->assertCreated();
    $ana = collect(($this->api)()->getJson('/api/accounts')->json('data'))->firstWhere('name', 'Ana Pérez')['id'];
    ($this->api)()->patchJson("/api/accounts/{$ana}", ['custom_fields' => ['pet_count' => 2, 'city' => 'Bogotá']])->assertOk();

    $segment = ($this->api)()->postJson('/api/segments', ['key' => 'at-risk', 'name' => 'En riesgo', 'rules' => ['operator' => 'and', 'conditions' => [
        ['field' => 'score.churn_risk', 'operator' => '>', 'value' => '0'],
        ['field' => 'custom_fields.pet_count', 'operator' => '>=', 'value' => '2'],
        ['field' => 'custom_fields.city', 'operator' => 'contains', 'value' => 'bog'],
        ['field' => 'custom_fields.pet_count', 'operator' => 'is_set'],
    ]]])->assertCreated()->json('data.id');
    ($this->api)()->postJson("/api/segments/{$segment}/evaluate")->assertOk()->assertJsonPath('data.members_count', 1);
    ($this->api)()->getJson("/api/segments/{$segment}/members")->assertOk()->assertJsonPath('data.0.account.name', 'Ana Pérez');
    ($this->api)()->getJson("/api/segments/{$segment}/members?search=ana")->assertOk()->assertJsonPath('total', 1);
    ($this->api)()->getJson("/api/segments/{$segment}/members?search=bruno")->assertOk()->assertJsonPath('total', 0);
    ($this->api)()->postJson('/api/segments', ['key' => 'at-risk', 'name' => 'Duplicado'])->assertUnprocessable();

    ($this->api)()->getJson('/api/insights/backtest')->assertOk()->assertJsonPath('data.evaluated_purchases', 3);
});

it('hides the B2C intelligence from plans without the module', function () {
    $starter = createTenant(['slug' => 'basic', 'plan' => 'starter']);
    $api = actingInTenant(ownerOf($starter), $starter);
    $api->getJson('/api/insights/scores')->assertNotFound();
    $api->getJson('/api/segments')->assertNotFound();
    $api->getJson('/api/commercial/inbox')->assertNotFound();
    $api->getJson('/api/communications/templates')->assertNotFound();
    $api->getJson('/api/accounts')->assertOk();
});

it('filters the catalog and lists its categories and brands', function () {
    $create = fn (array $data) => ($this->api)()->postJson('/api/products', $data)->assertCreated();
    $create(['name' => 'Croquetas perro 8 kg', 'sku' => 'A-1', 'category' => 'Alimento', 'brand' => 'Dogui', 'recurrence_type' => 'consumption', 'cycle_days' => 30, 'reminder_days' => 3]);
    $create(['name' => 'Pipeta antipulgas', 'sku' => 'B-1', 'category' => 'Antiparasitarios', 'brand' => 'Frontline', 'recurrence_type' => 'periodic_administration', 'cycle_days' => 90]);
    $create(['name' => 'Collar', 'sku' => 'C-1', 'category' => 'Accesorios', 'brand' => 'Dogui', 'recurrence_type' => 'occasional', 'is_active' => false]);

    $names = fn (string $query) => collect(($this->api)()->getJson('/api/products?'.$query)->assertOk()->json('data'))->pluck('name')->all();

    expect($names('category=Alimento'))->toBe(['Croquetas perro 8 kg'])
        ->and($names('brand=Dogui'))->toBe(['Collar', 'Croquetas perro 8 kg'])
        ->and($names('recurrence_type=periodic_administration'))->toBe(['Pipeta antipulgas'])
        ->and($names('cycle=without'))->toBe(['Collar'])
        ->and($names('cycle=with&brand=Dogui'))->toBe(['Croquetas perro 8 kg'])
        ->and($names('status=inactive'))->toBe(['Collar'])
        ->and($names('status=active&search=b-1'))->toBe(['Pipeta antipulgas']);

    ($this->api)()->getJson('/api/products/facets')->assertOk()
        ->assertJsonPath('data.categories', ['Accesorios', 'Alimento', 'Antiparasitarios'])
        ->assertJsonPath('data.brands', ['Dogui', 'Frontline']);
});

it('filters the cycles per account and product', function () {
    Carbon::setTestNow('2026-12-01 12:00:00');
    $orders = [];
    foreach (['2026-08-01', '2026-08-31', '2026-09-30', '2026-10-30'] as $i => $date) {
        $orders[] = petOrder("O-{$i}", $date);
    }
    $orders[] = petOrder('B-1', '2026-11-20', ['name' => 'Bruno', 'document_number' => '999', 'email' => 'bruno@example.com'], ['product_external_id' => 'P-2', 'product_name' => 'Arena gato 10 kg']);
    ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => $orders])->assertOk();

    $accounts = fn (string $query) => collect(($this->api)()->getJson('/api/insights/cycles?'.$query)->assertOk()->json('data'))->pluck('account.name')->all();

    // Upcoming (Bruno, 2026-12-20) before overdue (Ana, 2026-11-29).
    expect($accounts(''))->toBe(['Bruno', 'Ana Pérez'])
        ->and($accounts('search=bruno'))->toBe(['Bruno'])
        ->and($accounts('search=arena'))->toBe(['Bruno'])
        ->and($accounts('pattern=regular'))->toBe(['Ana Pérez'])
        ->and($accounts('pattern=insufficient_data'))->toBe(['Bruno'])
        ->and($accounts('source=product_default'))->toBe(['Bruno'])
        ->and($accounts('due=overdue'))->toBe(['Ana Pérez'])
        ->and($accounts('due=next_30'))->toBe(['Bruno'])
        ->and($accounts('changed=1'))->toBe([]);

    ($this->api)()->getJson('/api/insights/cycles?pattern=regular')->assertJsonPath('data.0.standard_deviation_days', fn ($value) => $value !== null);
});

it('deletes a pet from an account but keeps the purchases that named it', function () {
    $account = ($this->api)()->postJson('/api/accounts', ['type' => 'person', 'name' => 'Ana Pérez', 'document_type' => 'CC', 'document_number' => '1020300', 'email' => 'ana@example.com'])->json('data.id');
    ($this->api)()->postJson('/api/custom-objects', [
        'key' => 'mascota', 'label' => 'Mascota', 'plural_label' => 'Mascotas',
        'fields' => [['key' => 'nombre', 'label' => 'Nombre', 'type' => 'text', 'required' => true]],
    ])->assertCreated();
    $pet = ($this->api)()->postJson('/api/custom-objects/mascota/records', ['account_id' => $account, 'data' => ['nombre' => 'Zeus']])->assertCreated()->json('id');
    ($this->api)()->postJson('/api/custom-objects/mascota/records', ['account_id' => $account, 'data' => ['nombre' => 'Michi']])->assertCreated();

    ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => [
        petOrder('O-1', '2026-10-01', [], ['pet_record_id' => $pet]),
    ]])->assertOk()->assertJsonPath('meta.unmatched', 0);
    $order = ($this->api)()->getJson('/api/orders')->assertJsonCount(1, 'data')->json('data.0.id');
    ($this->api)()->getJson("/api/orders/{$order}")->assertJsonPath('data.items.0.pet_record_id', $pet);

    $member = memberOf($this->tenant, Permissions::ROLE_MEMBER);
    actingInTenant($member, $this->tenant)->deleteJson("/api/custom-objects/mascota/records/{$pet}")->assertForbidden();

    ($this->api)()->deleteJson("/api/custom-objects/mascota/records/{$pet}")->assertNoContent();
    ($this->api)()->deleteJson("/api/custom-objects/mascota/records/{$pet}")->assertNotFound();

    ($this->api)()->getJson("/api/accounts/{$account}/overview")->assertOk()
        ->assertJsonCount(1, 'linked_objects.0.records')->assertJsonPath('linked_objects.0.records.0.data.nombre', 'Michi');
    ($this->api)()->getJson("/api/orders/{$order}")->assertOk()
        ->assertJsonPath('data.items.0.product_name', 'Croquetas 8 kg')->assertJsonPath('data.items.0.pet_record_id', null);
});

/** @param list<string> $dates */
function buysOn(object $test, string $document, string $productId, array $dates, array $item = []): void
{
    $orders = array_map(fn (string $date, int $i) => petOrder("{$document}-{$productId}-{$i}", $date, ['name' => "Cliente {$document}", 'document_number' => $document, 'email' => null],
        ['product_external_id' => $productId, 'product_name' => "Producto {$productId}", 'cycle_days' => null, 'reminder_days' => null, ...$item]), $dates, array_keys($dates));
    ($test->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => $orders])->assertOk();
}

function cycleOf(object $test, string $document): AccountProductCycle
{
    return asTenant($test->tenant, fn () => AccountProductCycle::query()->whereRelation('account', 'document_number', $document)->sole());
}

it('counts the invoices of one day as a single purchase', function () {
    Carbon::setTestNow('2026-12-29 12:00:00');
    // 8 pm and 9 pm in Bogotá are already the next day in UTC.
    buysOn($this, '100', 'P-1', ['2026-10-01 10:00', '2026-10-01 10:05', '2026-10-31 20:00', '2026-10-31 21:00', '2026-11-30 09:00']);

    $cycle = cycleOf($this, '100');
    expect($cycle->purchase_count)->toBe(3)->and((float) $cycle->average_days)->toBe(30.0)
        ->and($cycle->cycle_days)->toBe(30)->and($cycle->pattern)->toBe('regular');
});

it('falls back to the category cycle and discards averages below the minimum', function () {
    Carbon::setTestNow('2026-12-29 12:00:00');
    $food = fn (string $path) => ['category' => 'ADULTO', 'attributes' => ['category_path' => $path]];
    ($this->api)()->postJson('/api/integrations/products/sync', ['source' => 'esuite', 'products' => [
        ['external_id' => 'SECO', 'name' => 'Seco', ...$food('ALIMENTOS > ALIMENTO SECO > ADULTO')],
        ['external_id' => 'HUMEDO', 'name' => 'Húmedo', ...$food('ALIMENTOS > ALIMENTO HÚMEDO')],
        ['external_id' => 'PROPIO', 'name' => 'Propio', 'cycle_days' => 60, ...$food('ALIMENTOS > ALIMENTO SECO')],
        ['external_id' => 'JUGUETE', 'name' => 'Juguete', 'category' => 'ALIMENTOS PARA AVES'],
    ]])->assertOk();
    $settings = ['minimum_days' => 10, 'categories' => [
        ['path' => 'ALIMENTOS', 'cycle_days' => 20, 'reminder_days' => 4],
        ['path' => 'Alimentos > Alimento seco', 'cycle_days' => 35],
        ['path' => 'ALIMENTOS > ALIMENTO HÚMEDO', 'minimum_days' => 3],
    ]];
    $saved = ($this->api)()->putJson('/api/insights/cycle-settings', $settings)->assertOk()->json('data');
    expect($saved['minimum_days'])->toBe(10)
        ->and(array_column($saved['categories'], 'level', 'path'))->toBe([
            'ALIMENTOS' => 1, 'ALIMENTOS > ALIMENTO HÚMEDO' => 2, 'ALIMENTOS > ALIMENTO SECO' => 2, 'ALIMENTOS > ALIMENTO SECO > ADULTO' => 3, 'ALIMENTOS PARA AVES' => 1,
        ])
        ->and(array_column($saved['categories'], 'products', 'path')['ALIMENTOS'])->toBe(3);

    $short = ['2026-12-01', '2026-12-06', '2026-12-10'];
    buysOn($this, '1', 'SECO', $short);
    buysOn($this, '2', 'HUMEDO', $short);
    buysOn($this, '3', 'PROPIO', $short);
    buysOn($this, '4', 'JUGUETE', $short);
    buysOn($this, '5', 'SECO', ['2026-12-10']);
    buysOn($this, '6', 'SECO', ['2026-10-01', '2026-11-01', '2026-12-01']);

    // Average of 4.5 days discarded: the closest category with a cycle, reminder from its parent.
    $dry = cycleOf($this, '1');
    expect((float) $dry->average_days)->toBe(4.5)->and($dry->average_discarded)->toBeTrue()->and($dry->pattern)->toBe('insufficient_data')
        ->and($dry->cycle_source)->toBe('category_default')->and($dry->cycle_days)->toBe(35)->and($dry->reminder_days)->toBe(4)
        ->and($dry->next_estimated_at->toDateString())->toBe('2027-01-14');
    // The wet food subcategory accepts shorter cycles.
    expect(cycleOf($this, '2')->only(['cycle_source', 'cycle_days', 'average_discarded']))->toBe(['cycle_source' => 'history', 'cycle_days' => 5, 'average_discarded' => false]);
    // The product's own cycle wins over its category.
    expect(cycleOf($this, '3')->only(['cycle_source', 'cycle_days', 'average_discarded']))->toBe(['cycle_source' => 'product_default', 'cycle_days' => 60, 'average_discarded' => true]);
    // A similar name is not a subcategory: no default, no estimate.
    expect(cycleOf($this, '4')->only(['cycle_days', 'next_estimated_at', 'average_discarded']))->toBe(['cycle_days' => null, 'next_estimated_at' => null, 'average_discarded' => true]);
    expect(cycleOf($this, '5')->only(['cycle_source', 'cycle_days', 'average_discarded']))->toBe(['cycle_source' => 'category_default', 'cycle_days' => 35, 'average_discarded' => false]);
    expect(cycleOf($this, '6')->cycle_source)->toBe('history');

    ($this->api)()->getJson('/api/insights/cycles?discarded=1')->assertOk()->assertJsonPath('total', 3);
    ($this->api)()->getJson('/api/insights/cycles?source=category_default')->assertOk()->assertJsonPath('total', 2);
    // Dry food, dates 5 and 4 days apart: estimated with 35. Wet food: 20 and 20. Own cycle: 60. Third purchases use the default too (one interval). October's: 31 and 30 against 35.
    ($this->api)()->getJson('/api/insights/backtest')->assertOk()->assertJsonPath('data.evaluated_purchases', 8);
});

it('keeps the inbox task of a purchase whose average was discarded', function () {
    Carbon::setTestNow('2026-12-29 12:00:00');
    buysOn($this, '1', 'SECO', ['2026-12-15', '2026-12-20', '2026-12-25']);
    $tasks = fn () => asTenant($this->tenant, function () {
        app(GenerateCommercialTasks::class)->handle();

        return DB::table('account_activities')->where('source_key', 'like', 'replenishment-cycle:%')->get(['completed_at', 'outcome']);
    });
    expect($tasks())->toHaveCount(1);

    ($this->api)()->putJson('/api/insights/cycle-settings', ['minimum_days' => 10, 'categories' => []])->assertOk();
    ($this->api)()->postJson('/api/insights/recalculate')->assertOk();
    expect(cycleOf($this, '1')->next_estimated_at)->toBeNull()
        ->and($tasks())->toHaveCount(1)->and($tasks()->first()->outcome)->toBeNull();
});

it('validates the cycle settings and who may change them', function () {
    ($this->api)()->getJson('/api/insights/cycle-settings')->assertOk()->assertJsonPath('data.minimum_days', 0);
    ($this->api)()->putJson('/api/insights/cycle-settings', ['minimum_days' => 10, 'categories' => [['path' => 'ALIMENTOS', 'cycle_days' => 10, 'reminder_days' => 10]]])
        ->assertUnprocessable()->assertJsonValidationErrors('categories.0.reminder_days');
    ($this->api)()->putJson('/api/insights/cycle-settings', ['minimum_days' => -1, 'categories' => []])->assertUnprocessable();

    $viewer = memberOf($this->tenant);
    actingInTenant($viewer, $this->tenant)->putJson('/api/insights/cycle-settings', ['minimum_days' => 5, 'categories' => []])->assertForbidden();
});
