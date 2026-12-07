<?php

namespace App\Domain\Sales\Http\Controllers;

use App\Domain\Identity\Permissions;
use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Sales\Http\Requests\SalesSettingsRequest;
use App\Domain\Sales\Support\SalesSettings;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/**
 * B2B sales settings: repurchase opportunities, quotes, order destination
 * and the web form (its URL and token).
 *
 * @tags Ventas B2B
 */
class SalesSettingsController extends Controller
{
    public function show(TenantContext $context, ConnectorManager $connectors): JsonResponse
    {
        abort_unless(Feature::active('b2b'), 404);
        Gate::authorize(Permissions::ACCOUNTS_VIEW);
        $tenant = $context->getOrFail();

        return response()->json(['data' => $this->present($tenant, SalesSettings::of($tenant), $connectors)]);
    }

    public function update(SalesSettingsRequest $request, TenantContext $context, ConnectorManager $connectors): JsonResponse
    {
        $tenant = $context->getOrFail();
        $settings = SalesSettings::of($tenant)->with($request->validated());
        if ($settings->leadFormEnabled && $settings->leadFormToken === null) {
            $settings = $settings->with(['lead_form_token' => $this->token()]);
        }
        $settings->save($tenant);

        return response()->json(['data' => $this->present($tenant, $settings, $connectors)]);
    }

    public function rotateFormToken(TenantContext $context, ConnectorManager $connectors): JsonResponse
    {
        abort_unless(Feature::active('b2b'), 404);
        Gate::authorize(Permissions::SETTINGS_MANAGE);
        $tenant = $context->getOrFail();
        $settings = SalesSettings::of($tenant)->with(['lead_form_token' => $this->token()]);
        $settings->save($tenant);

        return response()->json(['data' => $this->present($tenant, $settings, $connectors)]);
    }

    /** @return array<string, mixed> */
    private function present(Tenant $tenant, SalesSettings $settings, ConnectorManager $connectors): array
    {
        $data = $settings->toArray();
        // Only who manages settings sees the form token.
        if (! Gate::allows(Permissions::SETTINGS_MANAGE)) {
            $data['lead_form_token'] = null;
        }

        return [
            ...$data,
            'lead_form_url' => url('/api/forms/leads/'.$tenant->slug),
            'erp_orders_supported' => $connectors->orders()->supportsOrders(),
            'credit_supported' => $connectors->credit()->supportsCredit(),
        ];
    }

    private function token(): string
    {
        return 'lf_'.Str::random(40);
    }
}
