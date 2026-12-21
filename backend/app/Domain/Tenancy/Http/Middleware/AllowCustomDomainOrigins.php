<?php

namespace App\Domain\Tenancy\Http\Middleware;

use App\Domain\Tenancy\CustomDomains\CustomDomain;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS for companies' own domains. config/cors.php only knows the platform's
 * subdomains ({slug}.{root}); when a request comes from a verified own domain
 * (https://crm.laholandapets.com), this adds that exact origin for the request.
 * Runs before HandleCors, which reads the cors config on every request.
 * The public domain lookup (/api/tenant-domains/{host}) is open to any origin.
 */
class AllowCustomDomainOrigins
{
    public function handle(Request $request, Closure $next): Response
    {
        // The lookup is public and is asked from domains not verified yet: any
        // origin may read its answer, so the front can say "unknown domain".
        if ($request->is('api/tenant-domains/*')) {
            config()->push('cors.allowed_origins', '*');

            return $next($request);
        }

        $origin = (string) $request->headers->get('Origin');
        $host = $origin === '' ? null : parse_url($origin, PHP_URL_HOST);

        if (is_string($host) && $request->is('api/*') && CustomDomain::tenantFor($host) !== null) {
            config()->push('cors.allowed_origins', $origin);
        }

        return $next($request);
    }
}
