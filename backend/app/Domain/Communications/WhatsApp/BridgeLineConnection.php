<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Bridge\BridgeWebhook;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Connects a company's conversations to one of its Bridge lines and keeps the
 * event subscription that makes Bridge notify each message.
 */
final class BridgeLineConnection
{
    public static function webhookUrl(Tenant $tenant): string
    {
        return BridgeWebhook::url($tenant).'/messages';
    }

    public function connect(Tenant $tenant, string $lineId): BridgeLine
    {
        $client = BridgeClient::forSettings(BridgeSettings::of($tenant));
        $number = self::find($client->numbers(), $lineId)
            ?? throw ValidationException::withMessages(['phone_number_id' => 'Esa línea no está autorizada en la clave de Bridge de la empresa.']);
        $line = $this->subscribed($client, $tenant, $number);
        BridgeLine::save($tenant, $line);

        return $line;
    }

    /** Stops Bridge's notifications. The provider itself is changed by whoever calls this. */
    public function release(Tenant $tenant): void
    {
        $line = BridgeLine::of($tenant);
        $settings = BridgeSettings::of($tenant);
        if ($line?->subscriptionId !== null && $settings->configured()) {
            $this->unsubscribe(BridgeClient::forSettings($settings), $line->subscriptionId);
        }
    }

    /**
     * Saves a new Bridge key. Subscriptions belong to the key that created them,
     * so the line is subscribed again before the old key is let go.
     *
     * @param  list<array{id: string, phone: string|null, name: string|null, calls_enabled: bool}>  $numbers  lines of the new key
     */
    public function changeKey(Tenant $tenant, BridgeSettings $new, array $numbers): void
    {
        $line = BridgeLine::of($tenant);
        if ($line === null) {
            BridgeSettings::save($tenant, $new);

            return;
        }
        $number = self::find($numbers, $line->id)
            ?? throw ValidationException::withMessages(['api_key' => "Esta clave no tiene la línea {$line->name}, que la empresa usa en Conversaciones. Cambia primero la línea en la pestaña WhatsApp."]);
        $old = BridgeSettings::of($tenant);
        $renewed = $this->subscribed(BridgeClient::forSettings($new), $tenant, $number);
        if ($line->subscriptionId !== null && $line->subscriptionId !== $renewed->subscriptionId && $old->configured() && $old->apiKey !== $new->apiKey) {
            $this->unsubscribe(BridgeClient::forSettings($old), $line->subscriptionId);
        }
        BridgeSettings::save($tenant, $new);
        BridgeLine::save($tenant, $renewed);
    }

    /** @param array{id: string, phone: string|null, name: string|null, calls_enabled: bool} $number */
    private function subscribed(BridgeClient $client, Tenant $tenant, array $number): BridgeLine
    {
        [$id, $secret] = $this->subscribe($client, $tenant, $number['id']);

        return new BridgeLine(
            id: $number['id'],
            name: $number['name'] ?? $number['phone'] ?? $number['id'],
            phone: $number['phone'],
            connectedAt: now()->toIso8601String(),
            subscriptionId: $id,
            webhookSecret: $secret,
        );
    }

    /** @return array{string|null, string|null} subscription id and signing secret, which Bridge shows only once */
    private function subscribe(BridgeClient $client, Tenant $tenant, string $lineId): array
    {
        $url = self::webhookUrl($tenant);
        if (! BridgeWebhook::isPublic($url)) {
            return [null, null];
        }
        foreach ((array) ($client->get('/event-subscriptions')['items'] ?? []) as $item) {
            if (is_array($item) && ($item['callback_url'] ?? null) === $url && is_string($item['id'] ?? null)) {
                $this->unsubscribe($client, $item['id']);
            }
        }
        // The body comes from Bridge's Postman collection: its OpenAPI does not describe it.
        $created = $client->post('/event-subscriptions', [
            'name' => mb_substr('Rayo CRM · Conversaciones · '.$tenant->name, 0, 120),
            'phone_number_id' => $lineId,
            'callback_url' => $url,
            'events' => ['message', 'status'],
        ]);
        $item = is_array($created['item'] ?? null) ? $created['item'] : [];
        $secret = $created['webhook_secret'] ?? $created['secret'] ?? $item['webhook_secret'] ?? $item['secret'] ?? null;
        $id = $item['id'] ?? $created['id'] ?? null;
        if (! is_string($secret) || $secret === '') {
            throw new BridgeError('Bridge no devolvió el secreto de la suscripción.');
        }

        return [is_string($id) ? $id : null, $secret];
    }

    /** A subscription left behind only makes Bridge call an address that rejects it, so this never blocks a change. */
    private function unsubscribe(BridgeClient $client, string $subscriptionId): void
    {
        try {
            $client->delete('/event-subscriptions/'.rawurlencode($subscriptionId));
        } catch (BridgeError $error) {
            if ($error->httpStatus !== 404) {
                Log::warning('Bridge event subscription could not be deleted.', ['subscription_id' => $subscriptionId, 'error' => $error->getMessage()]);
            }
        }
    }

    /**
     * @param  list<array{id: string, phone: string|null, name: string|null, calls_enabled: bool}>  $numbers
     * @return array{id: string, phone: string|null, name: string|null, calls_enabled: bool}|null
     */
    private static function find(array $numbers, string $lineId): ?array
    {
        foreach ($numbers as $number) {
            if ($number['id'] === $lineId) {
                return $number;
            }
        }

        return null;
    }
}
