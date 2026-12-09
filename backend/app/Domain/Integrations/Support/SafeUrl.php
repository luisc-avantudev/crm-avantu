<?php

namespace App\Domain\Integrations\Support;

/**
 * Guards URLs the CRM calls on a tenant's behalf (outgoing webhooks and
 * connectors): HTTPS only, and never an address inside our own network.
 */
final class SafeUrl
{
    /** @return string|null why the URL is refused, or null when it is fine */
    /**
     * @param  bool  $allowHttp  only for source systems that are served without TLS (the eSuite test server)
     */
    public static function problem(string $url, bool $allowHttp = false): ?string
    {
        $parts = parse_url($url);
        $schemes = $allowHttp ? ['https', 'http'] : ['https'];
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', $schemes, true) || empty($parts['host'])) {
            return $allowHttp ? 'La URL debe empezar por https:// o http://.' : 'La URL debe empezar por https://.';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'La URL no puede llevar usuario ni contraseña.';
        }
        if (config('integrations.allow_private_networks')) {
            return null;
        }
        $host = trim($parts['host'], '[]');
        if (in_array(strtolower($host), ['localhost', 'localhost.localdomain'], true) || str_ends_with(strtolower($host), '.local') || str_ends_with(strtolower($host), '.internal')) {
            return 'La URL apunta a una red interna.';
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return 'La URL apunta a una red interna.';
            }
        }

        return null;
    }
}
