<?php

namespace App\Domain\Repurchase\Http\Controllers;

use App\Domain\Integrations\Connectors\ConnectorManager;
use App\Domain\Repurchase\Http\Concerns\GuardsRepurchase;
use App\Domain\Repurchase\Http\Requests\UpdateRepurchaseSettingsRequest;
use App\Domain\Repurchase\Support\RepurchaseSettings;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Laravel\Pennant\Feature;

/** @tags Recompra */
class RepurchaseSettingsController extends Controller
{
    use GuardsRepurchase;

    public function show(TenantContext $context, ConnectorManager $connectors): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => $this->present(RepurchaseSettings::of($context->getOrFail()), $connectors)]);
    }

    public function update(UpdateRepurchaseSettingsRequest $request, TenantContext $context, ConnectorManager $connectors): JsonResponse
    {
        abort_unless(Feature::active('b2c'), 404);
        $settings = RepurchaseSettings::fromArray($request->validated());
        $tenant = $context->getOrFail();
        $tenant->settings = [...($tenant->settings ?? []), 'repurchase' => $settings->toArray()];
        $tenant->save();

        return response()->json(['data' => $this->present($settings, $connectors)]);
    }

    /** @return array<string, mixed> */
    private function present(RepurchaseSettings $settings, ConnectorManager $connectors): array
    {
        $integration = $connectors->integration();

        return [
            ...$settings->toArray(),
            'connector' => $integration !== null && $integration->isActive() ? $integration->provider : 'snapshot',
            'reservations_supported' => $connectors->reservations()->supportsReservations(),
        ];
    }
}
