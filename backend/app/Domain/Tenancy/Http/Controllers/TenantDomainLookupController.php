<?php

namespace App\Domain\Tenancy\Http\Controllers;

use App\Domain\Tenancy\CustomDomains\CustomDomain;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Public: which company a verified own domain belongs to. The front asks when
 * it is opened on a domain that is not a subdomain of the platform
 * (crm.laholandapets.com), and then sends that slug in X-Tenant as usual.
 *
 * @tags Tenancy
 */
class TenantDomainLookupController extends Controller
{
    /**
     * Resolve a company's own domain.
     *
     * @unauthenticated
     */
    public function __invoke(string $host): JsonResponse
    {
        $tenant = CustomDomain::tenantFor($host);
        abort_if($tenant === null, 404, __('tenancy.custom_domain_unknown'));

        return response()->json(['data' => ['slug' => $tenant->slug, 'name' => $tenant->name]]);
    }
}
