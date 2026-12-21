<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Tenancy\CustomDomains\CustomDomain;
use App\Domain\Tenancy\CustomDomains\DnsLookup;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Superadmin: a company's own domain (e.g. crm.laholandapets.com). Only the
 * platform administrator sets it. It serves the company only after the DNS
 * check finds the CNAME to the company's subdomain or the TXT token. See docs/dominio-propio.md.
 *
 * @tags Superadmin
 */
class TenantDomainController extends Controller
{
    /** The domain, its state and the DNS records the company must create. */
    public function show(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => $this->state($tenant)]);
    }

    /** Sets (or changes) the domain. It starts unverified, with a new token. */
    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $request->merge(['domain' => CustomDomain::normalize($request->string('domain')->toString())]);
        $data = $request->validate([
            'domain' => [
                'required', 'string', 'max:253',
                function (string $attribute, string $value, \Closure $fail): void {
                    if (! CustomDomain::isAllowed($value)) {
                        $fail(__('tenancy.custom_domain_invalid', ['root' => CustomDomain::rootDomain()]));
                    }
                },
                Rule::unique('tenants', 'custom_domain')->ignore($tenant->id),
            ],
        ], ['domain.unique' => __('tenancy.custom_domain_taken')], ['domain' => 'dominio']);

        $previous = $tenant->custom_domain;
        if ($previous !== $data['domain']) {
            $tenant->forceFill([
                'custom_domain' => $data['domain'],
                'custom_domain_token' => Str::random(40),
                'custom_domain_verified_at' => null,
            ])->save();
            CustomDomain::forget($previous);
            $this->log($tenant, 'custom_domain_set', 'Dominio propio configurado', ['domain' => $data['domain'], 'previous' => $previous]);
        }

        return response()->json(['data' => $this->state($tenant)]);
    }

    /**
     * Looks up the DNS records. When one proves ownership the domain becomes
     * active; otherwise it answers 422 with what was found.
     */
    public function verify(Tenant $tenant, DnsLookup $dns): JsonResponse
    {
        abort_if($tenant->custom_domain === null, 404);

        $check = CustomDomain::check($tenant, $dns);
        if (! $check['cname'] && ! $check['txt']) {
            throw ValidationException::withMessages(['domain' => __('tenancy.custom_domain_not_verified', [
                'domain' => $tenant->custom_domain,
                'target' => CustomDomain::cnameTarget($tenant),
                'found' => $check['cname_found'] ?? __('tenancy.custom_domain_nothing'),
            ])]);
        }

        if ($tenant->custom_domain_verified_at === null) {
            $tenant->forceFill(['custom_domain_verified_at' => now()])->save();
            CustomDomain::forget($tenant->custom_domain);
            $this->log($tenant, 'custom_domain_verified', 'Dominio propio verificado', ['domain' => $tenant->custom_domain, 'by' => $check['cname'] ? 'cname' : 'txt']);
        }

        return response()->json(['data' => [...$this->state($tenant), 'check' => $check]]);
    }

    /** Removes the domain: the company goes back to its subdomain only. */
    public function destroy(Tenant $tenant): JsonResponse
    {
        $previous = $tenant->custom_domain;
        if ($previous !== null) {
            $tenant->forceFill(['custom_domain' => null, 'custom_domain_token' => null, 'custom_domain_verified_at' => null])->save();
            CustomDomain::forget($previous);
            $this->log($tenant, 'custom_domain_removed', 'Dominio propio eliminado', ['domain' => $previous]);
        }

        return response()->json(['data' => $this->state($tenant)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(Tenant $tenant): array
    {
        $domain = $tenant->custom_domain;

        return [
            'domain' => $domain,
            'verified' => $tenant->custom_domain_verified_at !== null,
            'verified_at' => $tenant->custom_domain_verified_at?->toIso8601String(),
            'subdomain' => CustomDomain::cnameTarget($tenant),
            'front_url' => $tenant->frontUrl(),
            /**
             * DNS records the company creates at its DNS provider (one of the two is enough).
             *
             * @var list<array{type: string, name: string, value: string}>
             */
            'records' => $domain === null ? [] : [
                ['type' => 'CNAME', 'name' => $domain, 'value' => CustomDomain::cnameTarget($tenant)],
                ['type' => 'TXT', 'name' => CustomDomain::challengeName($domain), 'value' => (string) $tenant->custom_domain_token],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function log(Tenant $tenant, string $event, string $message, array $properties): void
    {
        activity('platform')
            ->performedOn($tenant)
            ->event($event)
            ->withProperties(['slug' => $tenant->slug, ...$properties])
            ->log($message);
    }
}
