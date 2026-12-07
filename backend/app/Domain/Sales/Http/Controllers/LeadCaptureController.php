<?php

namespace App\Domain\Sales\Http\Controllers;

use App\Domain\Sales\Actions\CaptureLead;
use App\Domain\Sales\Http\Requests\PublicLeadRequest;
use App\Domain\Sales\Support\SalesSettings;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Laravel\Pennant\Feature;

/**
 * Web-to-lead: the tenant's website posts its contact form here, with the
 * form token in X-Form-Token (or the `token` field). A filled `website`
 * field (a hidden honeypot) is accepted and silently dropped, as bots fill it.
 * See docs/sales.md.
 *
 * @tags Ventas B2B
 */
class LeadCaptureController extends Controller
{
    public function __invoke(PublicLeadRequest $request, string $tenantSlug, TenantContext $context, CaptureLead $capture): JsonResponse
    {
        $tenant = Tenant::query()->where('slug', $tenantSlug)->first();
        abort_unless($tenant !== null && $tenant->isOperational(), 404);
        $settings = SalesSettings::of($tenant);
        $token = (string) ($request->header('X-Form-Token') ?? $request->input('token', ''));
        abort_unless($settings->leadFormEnabled && $settings->leadFormToken !== null && hash_equals($settings->leadFormToken, $token), 404);

        if (filled($request->input('website'))) {
            return response()->json(['message' => 'Gracias, te contactaremos pronto.'], 202);
        }

        return $context->run($tenant, function () use ($request, $capture): JsonResponse {
            abort_unless(Feature::active('b2b'), 404);
            $capture->handle('form', [...$request->validated(), 'source_detail' => $request->validated('source_detail') ?? $request->headers->get('Origin')]);

            return response()->json(['message' => 'Gracias, te contactaremos pronto.'], 202);
        });
    }
}
