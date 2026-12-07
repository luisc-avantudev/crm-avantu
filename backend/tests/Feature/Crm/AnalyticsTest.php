<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Product;
use App\Domain\Analytics\Actions\RefreshAnalytics;
use App\Domain\Analytics\Support\Holdout;
use App\Domain\Communications\Actions\MaterializeDueJourneys;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Insights\Models\Segment;
use App\Domain\Insights\Models\SegmentMembership;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Scenario (tenant time zone America/Bogota, "today" 2027-04-10):
| 40 customers buy P1 on 2026-12-01. A reminder journey with a control group
| was due on 2027-01-10: customers 1–30 got it (10 replied), 31–40 were held out.
| 15 treated customers and 2 control customers bought within the 14-day window;
| customer 16 bought later (no conversion). In March customer 20 is recovered
| after a reminder and customer 40 comes back on their own.
*/
beforeEach(function () {
    Carbon::setTestNow('2027-04-10 12:00:00');
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth', 'timezone' => 'America/Bogota']);
    $this->owner = ownerOf($this->tenant);
    $this->api = fn () => actingInTenant($this->owner, $this->tenant);
    $this->sync = function (array $orders): void {
        ($this->api)()->postJson('/api/integrations/orders/sync', ['source' => 'esuite', 'orders' => $orders])->assertOk();
    };
    $this->order = fn (int $customer, string $id, string $date, int $price = 100000) => [
        'external_id' => $id, 'occurred_at' => $date,
        'customer' => ['name' => "Cliente {$customer}", 'document_number' => (string) $customer, 'email' => "c{$customer}@example.com"],
        'items' => [['product_external_id' => 'P1', 'product_name' => 'Croquetas', 'quantity' => 1, 'unit_price' => $price, 'cycle_days' => 30]],
    ];
});

function seedScenario(object $test): void
{
    $first = [];
    for ($i = 1; $i <= 40; $i++) {
        $first[] = ($test->order)($i, "F-{$i}", '2026-12-01 12:00:00');
    }
    ($test->sync)($first);

    $later = [];
    foreach ([...range(1, 15), 31, 32] as $i) {
        $later[] = ($test->order)($i, "J-{$i}", '2027-01-15 12:00:00');
    }
    $later[] = ($test->order)(16, 'L-16', '2027-02-20 12:00:00');
    $later[] = ($test->order)(20, 'R-20', '2027-03-05 12:00:00');
    $later[] = ($test->order)(40, 'R-40', '2027-03-15 12:00:00');
    ($test->sync)($later);

    $template = ($test->api)()->postJson('/api/communications/templates', ['key' => 'reposicion', 'name' => 'Reposición', 'channel' => 'whatsapp', 'body' => 'Hola'])->json('data.id');
    $test->journey = ($test->api)()->postJson('/api/communications/journeys', [
        'key' => 'reposicion', 'name' => 'Reposición', 'template_id' => $template, 'anchor' => 'next_estimated_at', 'offset_days' => 0,
        'holdout_percent' => 25, 'conversion_window_days' => 14,
    ])->assertCreated()->assertJsonPath('data.settings.holdout_percent', 25)->json('data.id');

    asTenant($test->tenant, function () use ($test) {
        $accounts = Account::query()->get()->keyBy(fn (Account $account) => (int) Str::after($account->name, 'Cliente '));
        $product = Product::query()->where('external_id', 'P1')->value('id');
        $message = fn (int $i, string $status, string $due, ?string $reason = null) => CommunicationMessage::query()->create([
            'account_id' => $accounts[$i]->id, 'journey_id' => $test->journey, 'product_id' => $product, 'channel' => 'whatsapp',
            'status' => $status, 'suppression_reason' => $reason, 'dedupe_key' => Str::random(40),
            'anchor_order_at' => '2026-12-01 12:00:00', 'scheduled_at' => $due, 'sent_at' => $reason === null ? $due : null,
        ]);
        for ($i = 1; $i <= 30; $i++) {
            $message($i, $i <= 10 ? 'replied' : 'delivered', '2027-01-10 12:00:00');
        }
        for ($i = 31; $i <= 40; $i++) {
            $message($i, 'suppressed', '2027-01-10 12:00:00', Holdout::REASON);
        }
        // A second reminder for customer 20, who comes back four days later.
        CommunicationMessage::query()->create([
            'account_id' => $accounts[20]->id, 'journey_id' => $test->journey, 'product_id' => $product, 'channel' => 'whatsapp', 'status' => 'sent',
            'dedupe_key' => Str::random(40), 'anchor_order_at' => '2027-01-31 12:00:00', 'scheduled_at' => '2027-03-01 12:00:00', 'sent_at' => '2027-03-01 12:00:00',
        ]);

        $active = Segment::query()->create(['key' => 'activos', 'name' => 'Activos']);
        $risk = Segment::query()->create(['key' => 'riesgo', 'name' => 'En riesgo']);
        SegmentMembership::query()->create(['segment_id' => $active->id, 'account_id' => $accounts[1]->id, 'entered_at' => '2026-12-15', 'exited_at' => '2027-02-10']);
        SegmentMembership::query()->create(['segment_id' => $risk->id, 'account_id' => $accounts[1]->id, 'entered_at' => '2027-02-10']);
        SegmentMembership::query()->create(['segment_id' => $active->id, 'account_id' => $accounts[2]->id, 'entered_at' => '2026-12-15']);
        $test->segments = ['active' => $active->id, 'risk' => $risk->id];
    });
}

it('shows the incremental result of the reminders against the control group', function () {
    seedScenario($this);
    ($this->api)()->postJson('/api/analytics/refresh')->assertOk()->assertJsonPath('message', 'Analítica actualizada.');

    $january = ($this->api)()->getJson('/api/analytics/report?from=2027-01&to=2027-01')->assertOk()->json('data');
    expect($january['journeys'])->toHaveCount(1);
    $result = $january['journeys'][0];
    expect($result['journey']['holdout_percent'])->toBe(25)
        ->and($result['treatment'])->toMatchArray(['units' => 30, 'delivered' => 30, 'replied' => 10, 'converted' => 15, 'conversion_rate' => 50])
        ->and($result['control'])->toMatchArray(['units' => 10, 'converted' => 2, 'conversion_rate' => 20])
        ->and($result['lift_points'])->toEqual(30)
        ->and($result['relative_lift'])->toEqual(150)
        ->and($result['incremental_conversions'])->toEqual(9)
        ->and($result['incremental_revenue'])->toEqual(900000)
        ->and($result['small_sample'])->toBeTrue()
        ->and($result['p_value'])->toBeLessThan(0.1);

    // The first quarter adds the March reminder of customer 20.
    $quarter = ($this->api)()->getJson('/api/analytics/report?from=2027-01&to=2027-03')->assertOk()->json('data.total');
    expect($quarter['treatment'])->toMatchArray(['units' => 31, 'converted' => 16])
        ->and($quarter['control'])->toMatchArray(['units' => 10, 'converted' => 2]);
});

it('builds monthly repurchase metrics, the reminder funnel and month-over-month comparisons', function () {
    seedScenario($this);
    asTenant($this->tenant, fn () => app(RefreshAnalytics::class)->handle());

    $months = collect(($this->api)()->getJson('/api/analytics/monthly?from=2026-12&to=2027-03')->assertOk()->json('data'))->keyBy('month');
    expect($months->keys()->all())->toBe(['2026-12', '2027-01', '2027-02', '2027-03']);

    expect($months['2026-12'])->toMatchArray(['orders' => 40, 'active_customers' => 40, 'new_customers' => 40, 'repurchase_rate' => 0]);
    expect($months['2027-01'])->toMatchArray([
        'orders' => 17, 'active_customers' => 17, 'new_customers' => 0, 'returning_customers' => 17,
        'customers_to_date' => 40, 'repeat_customers_to_date' => 17, 'repurchase_rate' => 42.5, 'avg_days_between_purchases' => 45,
        'recurring_active_customers' => 17,
        'estimate_evaluated' => 17, 'estimate_mae_days' => 15, 'estimate_within_tolerance' => 0,
        'reminders_sent' => 30, 'reminders_delivered' => 30, 'reminders_replied' => 10, 'reminders_converted' => 15,
    ]);
    expect($months['2027-01']['previous_month'])->toMatchArray(['orders' => 40, 'active_customers' => 40]);
    expect($months['2027-01']['previous_year'])->toBeNull();
    // Customer 20 (after a reminder) and customer 40 (on their own) came back after more than 90 days.
    expect($months['2027-03'])->toMatchArray(['recovered_accounts' => 2, 'recovered_after_reminder' => 1, 'reminders_sent' => 1, 'reminders_converted' => 1]);
    expect($months['2027-02'])->toMatchArray(['recovered_accounts' => 0, 'orders' => 1]);
});

it('builds cohorts by month of first purchase and the segment transition matrix', function () {
    seedScenario($this);
    asTenant($this->tenant, fn () => app(RefreshAnalytics::class)->handle());

    $cohorts = ($this->api)()->getJson('/api/analytics/cohorts?from=2026-12&to=2027-04')->assertOk()->json('data');
    expect($cohorts)->toHaveCount(1)
        ->and($cohorts[0]['cohort'])->toBe('2026-12')
        ->and($cohorts[0]['size'])->toBe(40)
        ->and(collect($cohorts[0]['months'])->pluck('active_customers', 'months_since')->all())->toBe([0 => 40, 1 => 17, 2 => 1, 3 => 2])
        ->and($cohorts[0]['months'][1]['retention'])->toEqual(42.5);

    $matrix = ($this->api)()->getJson('/api/analytics/segment-transitions?from=2027-02&to=2027-02')->assertOk()->json('data');
    $cells = collect($matrix['cells'])->mapWithKeys(fn (array $cell) => [($cell['from'] ?? 'none').'>'.($cell['to'] ?? 'none') => $cell['accounts']]);
    expect($cells->all())->toEqual([
        "{$this->segments['active']}>{$this->segments['active']}" => 1,
        "{$this->segments['active']}>{$this->segments['risk']}" => 1,
    ]);
    expect(collect($matrix['segments'])->pluck('name')->all())->toBe(['Activos', 'En riesgo', 'Sin segmento']);
});

it('exports each dataset as CSV', function () {
    seedScenario($this);
    asTenant($this->tenant, fn () => app(RefreshAnalytics::class)->handle());

    foreach (['monthly' => 'Tasa de recompra', 'cohorts' => 'Retención', 'transitions' => 'Segmento al inicio', 'report' => 'Conversiones incrementales'] as $dataset => $header) {
        $response = ($this->api)()->get("/api/analytics/export/{$dataset}?from=2027-01&to=2027-03")->assertOk();
        expect($response->headers->get('content-type'))->toContain('text/csv');
        $csv = $response->streamedContent();
        expect($csv)->toStartWith("\u{FEFF}")->toContain($header);
    }
    $report = ($this->api)()->get('/api/analytics/export/report?from=2027-01&to=2027-01')->streamedContent();
    expect($report)->toContain('Reposición;25;14;30;30;10;15;50;10;2;20;30;150;9;900000');
    ($this->api)()->get('/api/analytics/export/secret')->assertNotFound();
});

it('keeps analytics per tenant and behind the module and permissions', function () {
    seedScenario($this);
    asTenant($this->tenant, fn () => app(RefreshAnalytics::class)->handle());

    $other = createTenant(['slug' => 'otro', 'plan' => 'growth']);
    asTenant($other, fn () => app(RefreshAnalytics::class)->handle());
    $otherApi = actingInTenant(ownerOf($other), $other);
    expect($otherApi->getJson('/api/analytics/monthly?from=2026-12&to=2027-03')->assertOk()->json('data'))->toBe([]);
    expect($otherApi->getJson('/api/analytics/report?from=2027-01&to=2027-03')->assertOk()->json('data.journeys'))->toBe([]);
    expect(asTenant($other, fn () => DB::table('analytics_journey_results')->count()))->toBe(0);
    expect(asTenant($this->tenant, fn () => DB::table('analytics_journey_results')->count()))->toBeGreaterThan(0);

    $starter = createTenant(['slug' => 'basico', 'plan' => 'starter']);
    actingInTenant(ownerOf($starter), $starter)->getJson('/api/analytics/monthly')->assertNotFound();
    actingInTenant(ownerOf($starter), $starter)->postJson('/api/analytics/refresh')->assertNotFound();

    $member = actingInTenant(memberOf($this->tenant), $this->tenant);
    $member->getJson('/api/analytics/report')->assertOk();
    $member->postJson('/api/analytics/refresh')->assertForbidden();
    $member->putJson('/api/analytics/settings', ['inactive_days' => 60, 'active_window_days' => 60, 'accuracy_tolerance_days' => 5, 'attribution_days' => 10])->assertForbidden();

    ($this->api)()->getJson('/api/analytics/monthly?from=2027-03&to=2027-01')->assertUnprocessable()->assertJsonValidationErrors('from');
    ($this->api)()->getJson('/api/analytics/monthly?from=2024-01&to=2027-01')->assertUnprocessable()->assertJsonValidationErrors('from');
});

it('lets the tenant tune the definitions behind the metrics', function () {
    seedScenario($this);
    ($this->api)()->getJson('/api/analytics/settings')->assertOk()->assertJsonPath('data.inactive_days', 90);
    ($this->api)()->putJson('/api/analytics/settings', ['inactive_days' => 60, 'active_window_days' => 60, 'accuracy_tolerance_days' => 15, 'attribution_days' => 10])
        ->assertOk()->assertJsonPath('data.inactive_days', 60);
    $this->tenant->refresh();
    asTenant($this->tenant, fn () => app(RefreshAnalytics::class)->handle());

    $months = collect(($this->api)()->getJson('/api/analytics/monthly?from=2027-01&to=2027-03')->json('data'))->keyBy('month');
    // 81 days without buying now counts as recovered; a 15-day tolerance makes the January estimates accurate.
    expect($months['2027-02']['recovered_accounts'])->toBe(1)
        ->and($months['2027-01']['estimate_within_tolerance'])->toEqual(100)
        ->and($months['2027-03']['recovered_after_reminder'])->toBe(1);
});

it('holds out the control group when scheduling reminders', function () {
    ($this->sync)([($this->order)(1, 'F-1', '2027-03-01 12:00:00')]);
    $account = ($this->api)()->getJson('/api/accounts')->json('data.0.id');
    $contact = ($this->api)()->postJson("/api/accounts/{$account}/contacts", ['first_name' => 'Ana', 'phone' => '3001112233', 'is_primary' => true])->json('data.id');
    ($this->api)()->putJson("/api/accounts/{$account}/contacts/{$contact}/preferences", [
        'channel' => 'whatsapp', 'consent_status' => 'granted', 'consent_source' => 'Formulario web', 'legal_basis' => 'Autorización Ley 1581',
    ])->assertSuccessful();
    $template = ($this->api)()->postJson('/api/communications/templates', ['key' => 'r', 'name' => 'R', 'channel' => 'whatsapp', 'body' => 'Hola'])->json('data.id');
    $journey = ($this->api)()->postJson('/api/communications/journeys', [
        'key' => 'r', 'name' => 'R', 'template_id' => $template, 'anchor' => 'next_estimated_at', 'offset_days' => 0, 'is_active' => true, 'holdout_percent' => 50,
    ])->assertCreated()->json('data.id');
    ($this->api)()->patchJson("/api/communications/journeys/{$journey}", ['holdout_percent' => 51])->assertUnprocessable();

    asTenant($this->tenant, fn () => app(MaterializeDueJourneys::class)->handle());
    $held = asTenant($this->tenant, fn () => Holdout::inControl(CommunicationJourney::query()->findOrFail($journey), $account));
    $messages = asTenant($this->tenant, fn () => CommunicationMessage::query()->get());
    expect($messages)->toHaveCount(1);
    if ($held) {
        expect($messages[0])->status->toBe('suppressed')->suppression_reason->toBe('holdout')->contact_id->toBeNull();
    } else {
        expect($messages[0])->status->toBe('simulated')->contact_id->toBe($contact);
    }

    // Raising or lowering the share around the account's bucket moves it between groups.
    $bucket = Holdout::bucket($journey, $account);
    $journeyModel = new CommunicationJourney(['settings' => ['holdout_percent' => $bucket + 1]]);
    $journeyModel->id = $journey;
    expect(Holdout::inControl($journeyModel, $account))->toBe($bucket + 1 <= Holdout::MAX_PERCENT);
    $journeyModel->settings = ['holdout_percent' => $bucket];
    expect(Holdout::inControl($journeyModel, $account))->toBeFalse();
});

it('splits accounts into the control group in the configured share', function () {
    $journey = new CommunicationJourney(['settings' => ['holdout_percent' => 20]]);
    $journey->id = 7;
    $held = collect(range(1, 5000))->filter(fn (int $account) => Holdout::inControl($journey, $account))->count();
    expect($held)->toBeGreaterThan(900)->toBeLessThan(1100);
});
