<?php

namespace App\Domain\Integrations\Http\Middleware;

use App\Domain\Integrations\Models\ApiKey;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public API (/api/v1): authenticates the request with a tenant API key
 * (Authorization: Bearer crm_…), checks the ability the route needs, applies
 * the tenant's plan rate limit and sets the tenant context, so every query
 * stays inside the key's tenant (scopes and RLS) exactly as in the private API.
 *
 * Usage: AuthenticateApiKey::class.':write'
 */
class AuthenticateApiKey
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next, string $ability = 'read'): Response
    {
        $plain = $request->bearerToken();
        $key = is_string($plain) ? ApiKey::findActive($plain) : null;
        abort_if($key === null, 401, 'Clave de API inválida, vencida o revocada.');

        $tenant = Tenant::query()->find($key->tenant_id);
        abort_unless($tenant !== null && $tenant->isOperational(), 403, __('tenancy.suspended'));
        abort_unless($key->can($ability), 403, "La clave de API no tiene el permiso «{$ability}».");

        $perMinute = $tenant->limit('api_requests_per_minute') ?? 600;
        if (! RateLimiter::attempt('api-key:'.$tenant->id, $perMinute, fn () => true)) {
            abort(429, 'Demasiadas solicitudes. Intenta de nuevo en un minuto.');
        }

        $this->context->set($tenant);
        app()->setLocale(strtok($tenant->locale, '-') ?: config('app.locale'));
        if ($key->last_used_at === null || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }
        $request->attributes->set('api_key', $key);

        try {
            return $next($request);
        } finally {
            $this->context->forget();
        }
    }
}
