<?php

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\WhatsAppConversation;
use App\Domain\Communications\WhatsApp\BridgeLine;
use App\Domain\Communications\WhatsApp\WhatsAppSettings;
use App\Domain\Identity\Permissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    // 10:00 in Bogotá.
    Carbon::setTestNow('2026-12-22 15:00:00');
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    Http::fake(['*/messages' => Http::response(['item' => ['id' => 'hub-1']], 202)]);
    $this->connect = function ($tenant): void {
        BridgeSettings::save($tenant, new BridgeSettings('ah_live_key_1234', now()->toIso8601String()));
        BridgeLine::save($tenant, new BridgeLine('1098765', 'Principal', '+57 300 000 0000', now()->toIso8601String()));
    };
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth', 'timezone' => 'America/Bogota']);
    ($this->connect)($this->tenant);
    $this->owner = ownerOf($this->tenant);
    $this->ana = memberOf($this->tenant, Permissions::ROLE_ADMIN);
    $this->ana->update(['name' => 'Ana']);
    $this->beto = memberOf($this->tenant, Permissions::ROLE_ADMIN);
    $this->beto->update(['name' => 'Beto']);
    /** Each message: [time, sender (false = the customer), type, status]. */
    $this->talk = fn ($tenant, string $phone, $agent, array $messages, array $attributes = []) => asTenant($tenant, function () use ($phone, $agent, $messages, $attributes) {
        $conversation = WhatsAppConversation::query()->create(['phone_number_id' => '1098765', 'contact_id' => $phone, 'assigned_to' => $agent?->id, 'last_message_at' => now(), ...$attributes]);
        foreach ($messages as $message) {
            [$time, $sender] = $message;
            $conversation->messages()->create([
                'direction' => $sender === false ? 'incoming' : 'outgoing', 'sent_by' => $sender ? $sender->id : null, 'body' => 'x', 'occurred_at' => $time,
                'type' => $message[2] ?? 'text', 'status' => $sender === false ? null : ($message[3] ?? 'sent'),
            ]);
        }

        return $conversation->id;
    });
    $this->report = fn ($user, string $from = '2026-12-21', string $to = '2026-12-22') => actingInTenant($user, $this->tenant)->getJson("/api/conversations/performance?from={$from}&to={$to}");
});

afterEach(fn () => Carbon::setTestNow());

it('measures each agent from the first unanswered message to the first reply', function () {
    // Ana answers after 10 minutes (counted from the first of two messages) and after 30; her second message in a row is not another reply.
    ($this->talk)($this->tenant, '573001111111', $this->ana, [
        ['2026-12-21 14:00:00', false], ['2026-12-21 14:08:00', false], ['2026-12-21 14:10:00', $this->ana], ['2026-12-21 14:11:00', $this->ana],
        ['2026-12-21 15:00:00', false], ['2026-12-21 15:30:00', $this->ana], ['2026-12-21 15:31:00', false, 'reaction'],
    ]);
    // Beto's failed message answers nothing: the customer is still waiting since 13:00.
    ($this->talk)($this->tenant, '573002222222', $this->beto, [
        ['2026-12-20 12:00:00', false], ['2026-12-21 13:00:00', $this->beto], ['2026-12-22 13:00:00', false], ['2026-12-22 13:05:00', $this->beto, 'text', 'failed'],
    ]);
    // Both wrote here, and nobody has it.
    ($this->talk)($this->tenant, '573003333333', null, [['2026-12-21 16:00:00', $this->ana], ['2026-12-21 16:01:00', $this->beto], ['2026-12-22 14:00:00', false]]);

    $response = ($this->report)($this->owner)->assertOk()->assertJsonCount(3, 'data');
    expect($response->json('data.0'))->toBe([
        'id' => $this->ana->id, 'name' => 'Ana', 'conversations' => 2, 'messages' => 4, 'replies' => 2, 'median_reply_seconds' => 1200, 'late_replies' => 0,
        'resolved' => 0, 'open' => 1, 'waiting' => 0, 'oldest_waiting_at' => null,
    ])->and($response->json('data.1'))->toBe([
        'id' => $this->beto->id, 'name' => 'Beto', 'conversations' => 2, 'messages' => 2, 'replies' => 1, 'median_reply_seconds' => 90000, 'late_replies' => 1,
        'resolved' => 0, 'open' => 1, 'waiting' => 1, 'oldest_waiting_at' => '2026-12-22T13:00:00+00:00',
    ])->and($response->json('data.2'))->toMatchArray(['id' => null, 'conversations' => 0, 'open' => 1, 'waiting' => 1])
        ->and($response->json('meta.totals'))->toMatchArray([
            'conversations' => 3, 'messages' => 6, 'replies' => 3, 'median_reply_seconds' => 1800, 'open' => 3, 'waiting' => 2, 'oldest_waiting_at' => '2026-12-22T13:00:00+00:00',
        ]);
});

it('cuts the period by the company days and keeps the wait that started before', function () {
    // 04:30 UTC on the 22nd is still the 21st in Bogotá.
    ($this->talk)($this->tenant, '573001111111', $this->ana, [['2026-12-22 04:30:00', false], ['2026-12-22 04:40:00', $this->ana], ['2026-12-22 04:50:00', false], ['2026-12-22 05:20:00', $this->ana]]);

    ($this->report)($this->owner, '2026-12-21', '2026-12-21')->assertJsonPath('data.0.replies', 1)->assertJsonPath('data.0.median_reply_seconds', 600);
    ($this->report)($this->owner, '2026-12-22', '2026-12-22')->assertJsonPath('data.0.replies', 1)->assertJsonPath('data.0.median_reply_seconds', 1800);
    ($this->report)($this->owner, '2026-12-22', '2026-12-21')->assertJsonValidationErrors('to');
    ($this->report)($this->owner, '2025-01-01', '2026-12-21')->assertJsonValidationErrors('to');
});

it('counts who resolved each conversation', function () {
    $id = ($this->talk)($this->tenant, '573001111111', $this->ana, [['2026-12-22 14:00:00', false]]);
    foreach (['resolved', 'open', 'resolved'] as $status) {
        actingInTenant($this->beto, $this->tenant)->patchJson("/api/conversations/{$id}", ['status' => $status])->assertOk();
    }

    ($this->report)($this->owner)->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Beto')->assertJsonPath('data.0.resolved', 1)
        ->assertJsonPath('meta.totals.open', 0)->assertJsonPath('meta.totals.waiting', 0);
});

it('is only for administrators, of their own company and line', function () {
    $other = createTenant(['slug' => 'otra', 'plan' => 'growth']);
    ($this->connect)($other);
    ($this->talk)($other, '573001111111', ownerOf($other), [['2026-12-22 14:00:00', false], ['2026-12-22 14:01:00', ownerOf($other)]]);
    ($this->talk)($this->tenant, '573001111111', $this->ana, [['2026-12-22 14:00:00', false], ['2026-12-22 14:01:00', $this->ana]], ['phone_number_id' => '555']);

    ($this->report)($this->owner)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.totals.messages', 0);
    ($this->report)(memberOf($this->tenant))->assertForbidden();
});

it('sends companies on Chatwoot to its own reports', function () {
    $this->tenant->settings = [...$this->tenant->settings, 'whatsapp' => ['provider' => WhatsAppSettings::CHATWOOT, 'chatwoot' => [
        'base_url' => 'https://chat.example.com', 'account_id' => 1, 'token' => 'secret', 'inbox_id' => 2, 'inbox_name' => 'WhatsApp', 'phone' => null, 'connected_at' => now()->toIso8601String(),
    ]]];
    $this->tenant->save();

    ($this->report)($this->owner)->assertUnprocessable()->assertJsonPath('message', fn (string $message) => str_contains($message, 'Chatwoot'));
    actingInTenant($this->owner, $this->tenant)->postJson('/api/conversations', ['phone' => '3001234567'])->assertUnprocessable();
});

it('opens a conversation to write first, without listing it until something is sent', function () {
    asTenant($this->tenant, fn () => Account::query()->create(['type' => 'person', 'name' => 'Carla Ruiz', 'phone' => '300 123 4567']));
    $api = fn () => actingInTenant($this->ana, $this->tenant);

    $id = $api()->postJson('/api/conversations', ['phone' => '300 123 4567'])->assertOk()
        ->assertJsonPath('data.contact_phone', '+573001234567')->assertJsonPath('data.contact_name', 'Carla Ruiz')
        ->assertJsonPath('data.account.name', 'Carla Ruiz')->assertJsonPath('data.can_reply', false)->assertJsonPath('data.assignee_id', null)->json('data.id');
    $api()->postJson('/api/conversations', ['phone' => '+57 3001234567'])->assertJsonPath('data.id', $id);
    $api()->getJson('/api/conversations')->assertJsonCount(0, 'data')->assertJsonPath('meta.counts.all', 0);
    ($this->report)($this->owner)->assertJsonPath('meta.totals.open', 0);
    Http::assertNothingSent();

    Http::fake(['*/templates/77*' => Http::response(['item' => ['id' => '77', 'name' => 'hola', 'language' => 'es', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Hola']]]])]);
    $api()->postJson("/api/conversations/{$id}/template", ['template_id' => '77', 'values' => []])->assertCreated();
    $api()->getJson('/api/conversations')->assertJsonCount(1, 'data')->assertJsonPath('data.0.assignee', 'Ana');
});

it('refuses invalid numbers, the own line, who opted out and who cannot reply', function () {
    $start = fn ($user, string $phone) => actingInTenant($user, $this->tenant)->postJson('/api/conversations', ['phone' => $phone]);
    asTenant($this->tenant, function (): void {
        $account = Account::query()->create(['type' => 'person', 'name' => 'Baja']);
        $contact = Contact::query()->create(['account_id' => $account->id, 'first_name' => 'Baja', 'phone' => '3009998877']);
        ContactCommunicationPreference::query()->create(['account_id' => $account->id, 'contact_id' => $contact->id, 'channel' => 'whatsapp', 'consent_status' => 'withdrawn']);
    });

    $start($this->ana, '123')->assertJsonValidationErrors('phone');
    $start($this->ana, '3000000000')->assertJsonValidationErrors('phone');
    $start($this->ana, '3009998877')->assertUnprocessable();
    $start(memberOf($this->tenant), '3001234567')->assertForbidden();
    expect(asTenant($this->tenant, fn () => WhatsAppConversation::query()->count()))->toBe(0);
});
