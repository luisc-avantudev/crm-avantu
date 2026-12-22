<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\WhatsAppMessage;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Asks Bridge for the line's latest events. It is how messages arrive when the
 * CRM runs on a private address, and what recovers any lost notification.
 */
final class SyncBridgeConversations
{
    private const PER_PAGE = 200;

    /** Events that Bridge registers late are caught by asking again for the last minutes. */
    private const OVERLAP_MINUTES = 5;

    /** Whether a reply sent a moment ago still waits for WhatsApp's id; until then its statuses cannot be matched. */
    public static function awaitsId(BridgeLine $line): bool
    {
        return WhatsAppMessage::query()->where('direction', 'outgoing')->whereNull('provider_message_id')->whereNotNull('bridge_message_id')
            ->where('status', 'queued')->where('occurred_at', '>=', now()->subMinutes(10))
            ->whereHas('conversation', fn ($query) => $query->where('phone_number_id', $line->id))->exists();
    }

    /** @return array{received: int, stored: int} */
    public function handle(Tenant $tenant, BridgeLine $line): array
    {
        $client = BridgeClient::forSettings(BridgeSettings::of($tenant));
        $key = "whatsapp:bridge:{$tenant->id}:{$line->id}";
        $started = now();
        $since = Carbon::parse(Cache::get($key.':since') ?? $line->connectedAt)->subMinutes(self::OVERLAP_MINUTES);

        $events = [];
        $page = 0;
        do {
            $result = $client->get('/events', [
                'phone_number_id' => $line->id,
                'since' => $since->utc()->toIso8601ZuluString(),
                'page' => ++$page,
                'per_page' => self::PER_PAGE,
            ]);
            $items = array_values(array_filter((array) ($result['items'] ?? $result['data'] ?? []), 'is_array'));
            array_push($events, ...$items);
        } while (count($items) === self::PER_PAGE);

        $complete = [];
        foreach ($events as $event) {
            if (! IngestBridgeEvent::isComplete($event)) {
                // The list may bring only a summary: read each event once.
                $id = $event['id'] ?? null;
                if (! is_string($id) || Cache::has("{$key}:event:{$id}")) {
                    continue;
                }
                $detail = $client->get('/events/'.rawurlencode($id));
                $event = is_array($detail['item'] ?? null) ? $detail['item'] : $detail;
                Cache::put("{$key}:event:{$id}", true, now()->addHours(2));
            }
            $complete[] = $event;
        }
        // Bridge does not say in which order it lists them, and the screen shows them as stored. Statuses go last:
        // they only bring WhatsApp's id, which a reply gets from Bridge's notice of having sent it.
        usort($complete, fn (array $a, array $b): int => [IngestBridgeEvent::isStatus($a), IngestBridgeEvent::time($a)] <=> [IngestBridgeEvent::isStatus($b), IngestBridgeEvent::time($b)]);

        $ingest = new IngestBridgeEvent($line);
        $stored = count(array_filter($complete, fn (array $event): bool => $ingest->handle($event)));
        Cache::forever($key.':since', $started->toIso8601String());

        return ['received' => count($events), 'stored' => $stored];
    }
}
