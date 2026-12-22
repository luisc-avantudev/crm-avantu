<?php

use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\WhatsAppConversation;
use App\Domain\Communications\Models\WhatsAppMessage;
use App\Domain\Communications\WhatsApp\BridgeLine;
use App\Domain\Communications\WhatsApp\IngestBridgeEvent;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** Events as Bridge's team documented them (audio and status) and as its sandbox returned them (notice of a sent message). */
beforeEach(function () {
    Sleep::fake();
    Carbon::setTestNow('2026-12-22 15:01:00');
    config(['services.bridge.base_url' => 'https://bridge.avantu.tech']);
    $this->tenant = createTenant(['slug' => 'pets', 'plan' => 'growth']);
    BridgeSettings::save($this->tenant, new BridgeSettings('ah_live_key_1234', now()->toIso8601String()));
    $this->line = new BridgeLine('100000000000001', 'Principal', '+1 202 555 0142', now()->subDay()->toIso8601String(), 'sub-1', 'whsec-1');
    BridgeLine::save($this->tenant, $this->line);
    $this->channel = ['phoneNumberId' => '100000000000001', 'displayPhoneNumber' => '12025550142', 'field' => 'messages'];
    $this->audio = [
        'eventId' => '00000000-0000-4000-8000-000000000001', 'providerEventId' => 'wamid.entrada1', 'provider' => 'meta-whatsapp', 'eventType' => 'message',
        'channel' => $this->channel, 'contact' => ['waId' => '12025550123', 'name' => 'Ana'],
        'message' => [
            'id' => 'wamid.entrada1', 'from' => '12025550123', 'type' => 'audio', 'timestamp' => (string) now()->subMinutes(3)->timestamp,
            'content' => ['id' => '100000000000003', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true],
        ],
    ];
    $this->status = [
        'eventId' => '00000000-0000-4000-8000-000000000002', 'providerEventId' => 'wamid.salida1:delivered:1', 'provider' => 'meta-whatsapp', 'eventType' => 'status',
        'channel' => $this->channel,
        'status' => ['messageId' => 'wamid.salida1', 'status' => 'delivered', 'timestamp' => (string) now()->subMinute()->timestamp, 'recipientId' => '12025550123'],
    ];
    // Bridge's own notice of a message sent through it, as GET /events/{id} returns it.
    $this->notice = ['id' => 'ev-notice', 'event_type' => 'notification', 'source' => 'hub', 'status' => 'processed', 'phone_number_id' => '100000000000001', 'normalized_json' => [
        'channel' => ['phoneNumberId' => '100000000000001', 'displayPhoneNumber' => '+12025550142'],
        'contact' => ['name' => null, 'role' => 'recipient', 'waId' => '12025550123', 'providerId' => '12025550123'],
        'message' => ['id' => 'wamid.salida1', 'to' => '12025550123', 'from' => '+12025550142', 'text' => 'Hola', 'type' => 'text', 'content' => ['body' => 'Hola'], 'timestamp' => (string) now()->subMinute()->timestamp],
        'outbound' => ['id' => 'hub-1', 'origin' => 'api', 'campaignId' => null, 'campaignRecipientId' => null, 'dispatchToIntegrations' => false],
        'provider' => 'avantu-hub', 'direction' => 'outbound', 'eventType' => 'notification', 'rawObject' => 'avantu_hub',
    ]];
    $this->ingest = fn (array $event): bool => asTenant($this->tenant, fn () => (new IngestBridgeEvent($this->line))->handle($event));
    $this->reply = fn (): int => asTenant($this->tenant, fn () => WhatsAppConversation::query()->sole()->messages()->create([
        'direction' => 'outgoing', 'body' => 'Hola', 'status' => 'queued', 'bridge_message_id' => 'hub-1', 'occurred_at' => now()->subMinute(),
    ])->id);
});

afterEach(fn () => Carbon::setTestNow());

it('stores a voice note with what is needed to open it later', function () {
    expect(($this->ingest)($this->audio))->toBeTrue()->and(($this->ingest)($this->audio))->toBeFalse();
    $message = asTenant($this->tenant, fn () => WhatsAppMessage::query()->with('conversation')->sole());
    expect($message->only('direction', 'type', 'body'))->toBe(['direction' => 'incoming', 'type' => 'audio', 'body' => null])
        ->and($message->media)->toEqual(['id' => '100000000000003', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true])
        ->and($message->conversation->only('contact_id', 'contact_name', 'unread_count'))->toBe(['contact_id' => '12025550123', 'contact_name' => 'Ana', 'unread_count' => 1]);
});

it('links a reply with the notice of Bridge, so later statuses find it', function () {
    ($this->ingest)($this->audio);
    $reply = ($this->reply)();
    // Without the notice the status only has an id the CRM does not know yet.
    expect(($this->ingest)($this->status))->toBeFalse();
    expect(($this->ingest)($this->notice))->toBeTrue()->and(($this->ingest)($this->status))->toBeTrue();
    expect(asTenant($this->tenant, fn () => WhatsAppMessage::query()->find($reply)->status))->toBe('delivered')
        ->and(asTenant($this->tenant, fn () => WhatsAppMessage::query()->count()))->toBe(2);
});

it('fetches the notice within a minute after a reply, whatever the order Bridge lists', function () {
    Http::fake([
        'https://bridge.avantu.tech/api/v1/events?*' => Http::response(['items' => [['id' => 'ev-status'], ['id' => 'ev-notice']]]),
        'https://bridge.avantu.tech/api/v1/events/ev-status' => Http::response(['item' => ['id' => 'ev-status', 'normalized_json' => $this->status]]),
        'https://bridge.avantu.tech/api/v1/events/ev-notice' => Http::response(['item' => $this->notice]),
    ]);
    ($this->ingest)($this->audio);
    // 15:01 is not one of the five-minute reviews: with nothing pending, Bridge's notifications are enough.
    $this->artisan('tenants:run', ['artisan_command' => 'conversations:bridge-sync'])->assertSuccessful();
    Http::assertNothingSent();

    $reply = ($this->reply)();
    $this->artisan('tenants:run', ['artisan_command' => 'conversations:bridge-sync'])->assertSuccessful();
    expect(asTenant($this->tenant, fn () => WhatsAppMessage::query()->find($reply)->status))->toBe('delivered');
    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'phone_number_id=100000000000001'));
});
