<?php

use App\Domain\Accounts\Actions\GenerateCommercialTasks;
use App\Domain\Accounts\Models\AccountActivity;
use App\Domain\Identity\Permissions;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 12:00:00');
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);

    $line = fn (string $sku, float $price) => ['product_external_id' => $sku, 'product_name' => "Producto {$sku}", 'quantity' => 1, 'unit_price' => $price, 'cycle_days' => 30, 'reminder_days' => 5];
    $order = fn (string $id, string $date, string $name, string $doc, array $line) => ['external_id' => $id, 'occurred_at' => $date, 'customer' => ['name' => $name, 'document_number' => $doc], 'items' => [$line]];
    ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => [
        // Ana: reminder in 2 days (upcoming)
        $order('A-1', '2026-11-04', 'Ana', '1', $line('P1', 100000)),
        // Bruno: repurchase date passed 20 days ago (overdue)
        $order('B-1', '2026-10-12', 'Bruno', '2', $line('P1', 100000)),
        // Carla: three cheap orders, healthy (upsell)
        $order('C-1', '2026-10-20', 'Carla', '3', $line('P2', 10000)),
        $order('C-2', '2026-11-05', 'Carla', '3', $line('P2', 10000)),
        $order('C-3', '2026-11-25', 'Carla', '3', $line('P2', 10000)),
    ]])->assertOk();
});

it('fills the upcoming and overdue queues without duplicating tasks', function () {
    expect(asTenant($this->tenant, fn () => app(GenerateCommercialTasks::class)->handle()))->toBe(3)
        ->and(asTenant($this->tenant, fn () => app(GenerateCommercialTasks::class)->handle()))->toBe(0);

    $inbox = ($this->api)()->getJson('/api/commercial/inbox')->assertOk();
    $byAccount = collect($inbox->json('data'))->keyBy('account_name');
    expect($byAccount['Ana']['queue'])->toBe('upcoming_replenishment')
        ->and($byAccount['Bruno']['queue'])->toBe('overdue_repurchase')
        ->and($byAccount['Bruno']['title'])->toStartWith('Recompra vencida')
        ->and($inbox->json('meta.queues'))->toBe(['upcoming_replenishment' => 2, 'overdue_repurchase' => 1, 'lagging_segments' => 0, 'upsell' => 0]);
    // Higher priority first: Bruno is the most overdue.
    expect($inbox->json('data.0.account_name'))->toBe('Bruno');

    // When Ana's date passes, the same task moves to the overdue queue.
    Carbon::setTestNow('2026-12-12 12:00:00');
    asTenant($this->tenant, fn () => app(GenerateCommercialTasks::class)->handle());
    ($this->api)()->getJson('/api/commercial/inbox?queue=overdue_repurchase')->assertJsonCount(2, 'data');
});

it('uses the configured queues for lagging segments and upsell', function () {
    $segment = ($this->api)()->postJson('/api/segments', ['key' => 'todos', 'name' => 'Todos', 'rules' => ['operator' => 'and', 'conditions' => [['field' => 'name', 'operator' => 'is_set']]]])->json('data.id');
    ($this->api)()->postJson("/api/segments/{$segment}/evaluate")->assertJsonPath('data.members_count', 3);

    $settings = ($this->api)()->getJson('/api/commercial/inbox-settings')->assertOk()->json('data');
    $settings['upcoming_replenishment']['enabled'] = false;
    $settings['overdue_repurchase']['enabled'] = false;
    $settings['lagging_segments'] = ['enabled' => true, 'segment_ids' => [$segment], 'days_without_purchase' => 30];
    $settings['upsell'] = ['enabled' => true, 'min_orders' => 3, 'max_churn_risk' => 40, 'below_average_ratio' => 0.8];
    $settings['default_assignee'] = $this->owner->id;
    ($this->api)()->putJson('/api/commercial/inbox-settings', $settings)->assertOk()->assertJsonPath('data.lagging_segments.segment_ids', [$segment]);

    ($this->api)()->postJson('/api/commercial/inbox/generate')->assertOk()->assertJsonPath('data.created', 2);
    $tasks = collect(($this->api)()->getJson('/api/commercial/inbox')->json('data'));
    expect($tasks->where('queue', 'lagging_segments')->pluck('account_name')->all())->toBe(['Bruno'])
        ->and($tasks->where('queue', 'upsell')->pluck('account_name')->all())->toBe(['Carla'])
        ->and($tasks->pluck('assigned_to')->unique()->all())->toBe([$this->owner->id]);

    $other = createTenant(['slug' => 'other', 'plan' => 'growth']);
    $settings['default_assignee'] = ownerOf($other)->id;
    ($this->api)()->putJson('/api/commercial/inbox-settings', $settings)->assertUnprocessable()->assertJsonValidationErrors('default_assignee');
});

it('records the contact outcome and schedules a follow-up', function () {
    asTenant($this->tenant, fn () => app(GenerateCommercialTasks::class)->handle());
    $task = collect(($this->api)()->getJson('/api/commercial/inbox?queue=upcoming_replenishment')->json('data'))->firstWhere('account_name', 'Ana');
    $advisor = memberOf($this->tenant, Permissions::ROLE_ADMIN);

    ($this->api)()->postJson("/api/commercial/activities/{$task['id']}/outcome", ['outcome' => 'follow_up'])->assertUnprocessable();
    ($this->api)()->postJson("/api/commercial/activities/{$task['id']}/outcome", [
        'outcome' => 'follow_up', 'follow_up_at' => '2026-12-05 10:00:00', 'outcome_note' => 'Llamar el viernes', 'assigned_to' => $advisor->id, 'channel' => 'whatsapp',
    ])->assertOk()->assertJsonPath('data.outcome', 'follow_up');
    ($this->api)()->postJson("/api/commercial/activities/{$task['id']}/outcome", ['outcome' => 'contacted'])->assertStatus(409);

    $followUp = ($this->api)()->getJson("/api/commercial/inbox?assigned_to={$advisor->id}")->assertJsonCount(1, 'data')->json('data.0');
    expect($followUp['title'])->toStartWith('Seguimiento:')->and($followUp['channel'])->toBe('whatsapp')->and($followUp['queue'])->toBe('upcoming_replenishment');

    $member = memberOf($this->tenant, Permissions::ROLE_MEMBER);
    actingInTenant($member, $this->tenant)->getJson('/api/commercial/inbox')->assertOk();
    actingInTenant($member, $this->tenant)->postJson("/api/commercial/activities/{$followUp['id']}/outcome", ['outcome' => 'contacted'])->assertForbidden();
    actingInTenant($member, $this->tenant)->putJson('/api/commercial/inbox-settings', [])->assertForbidden();
});

it('records a customer who bought elsewhere or asked to be contacted later', function () {
    asTenant($this->tenant, fn () => app(GenerateCommercialTasks::class)->handle());
    $tasks = collect(($this->api)()->getJson('/api/commercial/inbox')->json('data'))->keyBy('account_name');

    // Bruno bought it from a competitor: the task closes as a lost sale.
    ($this->api)()->postJson("/api/commercial/activities/{$tasks['Bruno']['id']}/outcome", ['outcome' => 'bought_elsewhere', 'outcome_note' => 'Lo compró en el supermercado'])
        ->assertOk()->assertJsonPath('data.outcome', 'bought_elsewhere');

    // Ana asks to be called after payday: a date is required and a new task opens that day.
    ($this->api)()->postJson("/api/commercial/activities/{$tasks['Ana']['id']}/outcome", ['outcome' => 'postponed'])->assertUnprocessable();
    ($this->api)()->postJson("/api/commercial/activities/{$tasks['Ana']['id']}/outcome", ['outcome' => 'postponed', 'follow_up_at' => '2026-12-15 09:00:00'])
        ->assertOk()->assertJsonPath('data.outcome', 'postponed');

    $open = collect(($this->api)()->getJson('/api/commercial/inbox')->json('data'));
    expect($open->pluck('account_name')->sort()->values()->all())->toBe(['Ana', 'Carla'])
        ->and($open->firstWhere('account_name', 'Ana')['title'])->toStartWith('Aplazado por el cliente:')
        ->and($open->firstWhere('account_name', 'Ana')['due_at'])->toStartWith('2026-12-15');
    expect(collect(($this->api)()->getJson('/api/commercial/inbox?status=completed')->json('data'))->pluck('outcome', 'account_name')->all())
        ->toMatchArray(['Bruno' => 'bought_elsewhere', 'Ana' => 'postponed']);

    // Nothing new is generated for the same cycle the next morning.
    expect(asTenant($this->tenant, fn () => app(GenerateCommercialTasks::class)->handle()))->toBe(0);
});

it('never shows another tenant tasks', function () {
    asTenant($this->tenant, fn () => app(GenerateCommercialTasks::class)->handle());
    $task = asTenant($this->tenant, fn () => AccountActivity::query()->firstOrFail());
    $other = createTenant(['slug' => 'other', 'plan' => 'growth']);
    $api = actingInTenant(ownerOf($other), $other);
    $api->getJson('/api/commercial/inbox')->assertJsonCount(0, 'data');
    $api->postJson("/api/commercial/activities/{$task->id}/outcome", ['outcome' => 'contacted'])->assertNotFound();
});
