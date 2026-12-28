<?php

namespace App\Domain\Communications\Bridge;

use App\Domain\Tenancy\Models\Tenant;

/**
 * The campaign-events subscription that makes Bridge notify the CRM as soon as a
 * campaign or recipient changes. Bridge shows the signing secret only once, so it
 * is kept with the key in the tenant's Bridge settings. Without it the CRM still
 * learns every result through the periodic sync, just later.
 */
final class BridgeWebhook
{
    /** Bridge's X-Avantu-Timestamp may be this many seconds away from now. */
    public const TOLERANCE = 300;

    private const CAMPAIGN_EVENTS = ['campaign.status', 'campaign.recipient.status'];

    /** Need the email-tracking:read and transactional-emails:read permissions. */
    private const EMAIL_EVENTS = [
        'email.transactional.status', 'email.opened', 'email.clicked', 'email.delivered', 'email.bounced', 'email.spam_reported', 'email.unsubscribed',
    ];

    public static function url(Tenant $tenant): string
    {
        return rtrim((string) config('app.url'), '/').'/api/webhooks/bridge/'.$tenant->slug;
    }

    /** Bridge only calls public HTTPS addresses, not a CRM running on someone's computer. */
    public static function isPublic(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return str_starts_with($url, 'https://') && is_string($host) && ! in_array($host, ['localhost', '127.0.0.1'], true) && ! str_ends_with($host, '.localhost');
    }

    /**
     * Creates the subscription (replacing one Bridge already has for this URL) and stores
     * its secret. A key that may not read the email events still gets the campaign ones.
     */
    public function register(Tenant $tenant): BridgeSettings
    {
        $settings = BridgeSettings::of($tenant);
        $client = BridgeClient::forSettings($settings);
        $url = self::url($tenant);
        if (! self::isPublic($url)) {
            throw new BridgeError('Bridge solo puede avisar a una dirección pública con HTTPS, y este CRM corre en '.$url.'. Los resultados se siguen actualizando cada 5 minutos.', 422);
        }

        $body = [
            'url' => $url,
            'name' => mb_substr('Rayo CRM · '.$tenant->name, 0, 120),
            'channels' => ['whatsapp', 'email', 'sms'],
            'event_types' => [...self::CAMPAIGN_EVENTS, ...self::EMAIL_EVENTS],
            'email_scope' => 'both',
            'interaction_mode' => ['opens' => 'first', 'clicks' => 'first_per_link'],
        ];
        $emails = true;
        try {
            $created = $this->create($client, $body, $url);
        } catch (BridgeError $error) {
            // The client answers 422 to a missing permission.
            if ($error->httpStatus !== 422) {
                throw $error;
            }
            $emails = false;
            $created = $this->create($client, [...array_diff_key($body, ['email_scope' => 1, 'interaction_mode' => 1]), 'event_types' => self::CAMPAIGN_EVENTS], $url);
        }
        $secret = $created['secret'] ?? null;
        $id = $created['item']['id'] ?? $created['id'] ?? null;
        if (! is_string($secret) || $secret === '') {
            throw new BridgeError('Bridge no devolvió el secreto de la suscripción.');
        }
        $updated = new BridgeSettings($settings->apiKey, $settings->connectedAt, $secret, is_string($id) ? $id : null, $emails);
        BridgeSettings::save($tenant, $updated);

        return $updated;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<mixed>
     */
    private function create(BridgeClient $client, array $body, string $url): array
    {
        try {
            return $client->post('/campaign-event-subscriptions', $body);
        } catch (BridgeError $error) {
            if ($error->httpStatus !== 409) {
                throw $error;
            }
            // Bridge already has this URL (its secret was lost, or the key was reconnected): replace it.
            foreach ((array) ($client->get('/campaign-event-subscriptions')['items'] ?? []) as $item) {
                if (is_array($item) && ($item['url'] ?? null) === $url && is_string($item['id'] ?? null)) {
                    $client->delete('/campaign-event-subscriptions/'.rawurlencode($item['id']));
                }
            }

            return $client->post('/campaign-event-subscriptions', $body);
        }
    }

    /** Deletes the subscription in Bridge (if it still exists) and forgets its secret. */
    public function unregister(Tenant $tenant): BridgeSettings
    {
        $settings = BridgeSettings::of($tenant);
        if ($settings->webhookSubscriptionId !== null) {
            try {
                BridgeClient::forSettings($settings)->delete('/campaign-event-subscriptions/'.rawurlencode($settings->webhookSubscriptionId));
            } catch (BridgeError $error) {
                if ($error->httpStatus !== 404) {
                    throw $error;
                }
            }
        }
        $updated = new BridgeSettings($settings->apiKey, $settings->connectedAt);
        BridgeSettings::save($tenant, $updated);

        return $updated;
    }

    /** X-Avantu-Signature: sha256= HMAC-SHA256 of "{timestamp}.{raw body}" with the subscription secret. */
    public static function verify(string $secret, string $timestamp, string $body, string $signature): bool
    {
        if ($timestamp === '' || $signature === '') {
            return false;
        }
        $time = ctype_digit($timestamp) ? (int) $timestamp : strtotime($timestamp);
        if ($time === false) {
            return false;
        }
        // Milliseconds are accepted too.
        if ($time > 100_000_000_000) {
            $time = intdiv($time, 1000);
        }
        if (abs(time() - $time) > self::TOLERANCE) {
            return false;
        }
        $given = preg_replace('/^sha256=/', '', trim($signature)) ?? '';

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$body, $secret), $given);
    }

    /**
     * Signature of an event subscription (WhatsApp messages). Bridge signs these
     * over the raw body alone, as Avantu's other CRM verifies them; the form of the
     * campaign events is accepted too. Replays are harmless: events are stored once.
     */
    public static function verifyEvent(string $secret, string $timestamp, string $body, string $signature): bool
    {
        $given = preg_replace('/^sha256=/', '', trim($signature)) ?? '';

        return hash_equals(hash_hmac('sha256', $body, $secret), $given) || self::verify($secret, $timestamp, $body, $signature);
    }
}
