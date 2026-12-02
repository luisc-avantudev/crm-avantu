<?php

namespace App\Domain\Tenancy\Http\Middleware;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the tenant from the X-Tenant header (the subdomain the front is
 * served from), checks that the user belongs to it and sets the context.
 *
 * Superadmins may enter any tenant for support; each support session is
 * recorded in that tenant's audit log.
 */
class ResolveTenant
{
    public const HEADER = 'X-Tenant';

    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = strtolower(trim((string) $request->header(self::HEADER)));

        abort_if($slug === '', 400, __('tenancy.header_missing'));

        $tenant = Tenant::query()->where('slug', $slug)->first();

        abort_if($tenant === null, 404, __('tenancy.not_found'));

        /** @var User|null $user */
        $user = $request->user();

        abort_if($user === null, 401);

        $isMember = $user->belongsToTenant($tenant);
        $isSupport = ! $isMember && $user->is_superadmin;

        abort_unless($isMember || $isSupport, 403, __('tenancy.not_a_member'));
        abort_unless($tenant->isOperational() || $user->is_superadmin, 403, __('tenancy.suspended'));

        $this->context->set($tenant);
        // Roles and permissions are per tenant: never reuse ones loaded for another tenant.
        $user->unsetRelation('roles')->unsetRelation('permissions');
        app()->setLocale(strtok($tenant->locale, '-') ?: config('app.locale'));

        if ($isSupport) {
            $this->recordSupportAccess($tenant, $user, $request);
        }

        try {
            return $next($request);
        } finally {
            $this->context->forget();
        }
    }

    private function recordSupportAccess(Tenant $tenant, User $user, Request $request): void
    {
        // One audit entry per superadmin and tenant every 30 minutes.
        if (! Cache::add("support-access:{$tenant->id}:{$user->id}", true, now()->addMinutes(30))) {
            return;
        }

        activity('support')
            ->causedBy($user)
            ->event('support_access')
            ->withProperties(['method' => $request->method(), 'path' => $request->path(), 'ip' => $request->ip()])
            ->log('Acceso de soporte de un superadministrador');
    }
}
