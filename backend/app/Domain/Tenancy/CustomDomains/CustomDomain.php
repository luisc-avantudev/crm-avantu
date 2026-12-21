<?php

namespace App\Domain\Tenancy\CustomDomains;

use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Cache;

/**
 * A company's own domain (e.g. crm.laholandapets.com), besides its subdomain
 * {slug}.{root}. The platform administrator sets it, and it only serves the
 * company after a DNS record proves the company controls it:
 *
 *   - a CNAME from the domain to the company's own subdomain
 *     (crm.laholandapets.com -> laholandapets.rayocrm.com), or
 *   - a TXT record _rayocrm.{domain} with the company's token
 *     (for domains that can't have a CNAME, such as the root of a zone or one behind a proxy).
 *
 * Either one can only be created by whoever runs the domain's DNS, so no
 * company can take another's domain. See docs/dominio-propio.md.
 */
final class CustomDomain
{
    public const CHALLENGE_PREFIX = '_rayocrm';

    private const HOST_PATTERN = '/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    private const CACHE_PREFIX = 'custom-domain:';

    /**
     * Cleans what a person typed: lower case, without scheme, path, port or trailing dot.
     */
    public static function normalize(string $value): string
    {
        $host = strtolower(trim($value));
        $host = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host);
        $host = (string) preg_replace('#[/?\#].*$#', '', $host);
        $host = (string) preg_replace('#:\d+$#', '', $host);

        return rtrim($host, '.');
    }

    /**
     * Whether a (normalized) domain can be a company's own domain: a valid host
     * name that is neither the platform's root domain nor under it.
     */
    public static function isAllowed(string $domain): bool
    {
        $root = self::rootDomain();

        return preg_match(self::HOST_PATTERN, $domain) === 1
            && $domain !== $root
            && ! str_ends_with($domain, ".{$root}");
    }

    public static function rootDomain(): string
    {
        return strtolower((string) config('app.root_domain'));
    }

    /** Where the company's CNAME must point: its own subdomain. */
    public static function cnameTarget(Tenant $tenant): string
    {
        return $tenant->slug.'.'.self::rootDomain();
    }

    /** Name of the TXT record that holds the token. */
    public static function challengeName(string $domain): string
    {
        return self::CHALLENGE_PREFIX.'.'.$domain;
    }

    /**
     * Looks up both records for the tenant's domain.
     *
     * @return array{cname: bool, txt: bool, cname_found: string|null}
     */
    public static function check(Tenant $tenant, DnsLookup $dns): array
    {
        $domain = (string) $tenant->custom_domain;
        $cname = $dns->cname($domain);
        $token = (string) $tenant->custom_domain_token;

        return [
            'cname' => $cname === self::cnameTarget($tenant),
            'txt' => $token !== '' && in_array($token, array_map(trim(...), $dns->txt(self::challengeName($domain))), true),
            'cname_found' => $cname,
        ];
    }

    /**
     * The tenant a verified own domain belongs to, or null. Cached briefly:
     * the front asks on every page load.
     */
    public static function tenantFor(string $host): ?Tenant
    {
        $host = self::normalize($host);
        if (! self::isAllowed($host)) {
            return null;
        }

        $id = Cache::remember(self::CACHE_PREFIX.$host, now()->addMinutes(10), fn (): int => (int) Tenant::query()
            ->where('custom_domain', $host)
            ->whereNotNull('custom_domain_verified_at')
            ->value('id'));

        return $id === 0 ? null : Tenant::query()->find($id);
    }

    /** Drops the cached answer after the domain changes. */
    public static function forget(?string $domain): void
    {
        if ($domain !== null && $domain !== '') {
            Cache::forget(self::CACHE_PREFIX.$domain);
        }
    }
}
