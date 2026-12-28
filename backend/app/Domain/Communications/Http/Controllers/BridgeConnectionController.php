<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Bridge\BridgeWebhook;
use App\Domain\Communications\Bridge\EmailOptOuts;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Whether the company is connected to Bridge, and the WhatsApp lines it may use.
 * Only the platform administrator sets the key (Admin\TenantBridgeController);
 * here it is read-only and never returned, only its last characters.
 *
 * @tags Comunicaciones
 */
class BridgeConnectionController extends Controller
{
    use GuardsCommunications;

    public function show(TenantContext $context): JsonResponse
    {
        $this->guard();

        $tenant = $context->getOrFail();

        return response()->json(['data' => $this->present($tenant, BridgeSettings::of($tenant))]);
    }

    /**
     * Asks Bridge to notify the CRM as soon as a campaign or recipient changes.
     * Without it, results arrive with the sync every 5 minutes.
     */
    public function registerWebhook(TenantContext $context, BridgeWebhook $webhook): JsonResponse
    {
        $this->guard(manage: true);
        $tenant = $context->getOrFail();

        return response()->json(['data' => $this->present($tenant, $webhook->register($tenant))]);
    }

    /** Stops Bridge's notifications; results keep arriving with the periodic sync. */
    public function removeWebhook(TenantContext $context, BridgeWebhook $webhook): JsonResponse
    {
        $this->guard(manage: true);
        $tenant = $context->getOrFail();

        return response()->json(['data' => $this->present($tenant, $webhook->unregister($tenant))]);
    }

    /** @return array<string, mixed> */
    private function present(Tenant $tenant, BridgeSettings $settings): array
    {
        return [
            ...$settings->toPublicArray(),
            'webhook_url' => BridgeWebhook::url($tenant),
            // Email withdrawals of the CRM that Bridge does not have yet.
            'pending_opt_outs' => EmailOptOuts::pending($settings),
        ];
    }

    /** WhatsApp lines the saved key may use. */
    public function numbers(TenantContext $context): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => BridgeClient::forSettings(BridgeSettings::of($context->getOrFail()))->numbers()]);
    }
}
