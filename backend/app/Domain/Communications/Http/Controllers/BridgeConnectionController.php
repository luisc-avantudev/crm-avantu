<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Bridge\BridgeWebhook;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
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

        return response()->json(['data' => [...BridgeSettings::of($tenant)->toPublicArray(), 'webhook_url' => BridgeWebhook::url($tenant)]]);
    }

    /**
     * Asks Bridge to notify the CRM as soon as a campaign or recipient changes.
     * Without it, results arrive with the sync every 5 minutes.
     */
    public function registerWebhook(TenantContext $context, BridgeWebhook $webhook): JsonResponse
    {
        $this->guard(manage: true);
        $tenant = $context->getOrFail();

        return response()->json(['data' => [...$webhook->register($tenant)->toPublicArray(), 'webhook_url' => BridgeWebhook::url($tenant)]]);
    }

    /** Stops Bridge's notifications; results keep arriving with the periodic sync. */
    public function removeWebhook(TenantContext $context, BridgeWebhook $webhook): JsonResponse
    {
        $this->guard(manage: true);
        $tenant = $context->getOrFail();

        return response()->json(['data' => [...$webhook->unregister($tenant)->toPublicArray(), 'webhook_url' => BridgeWebhook::url($tenant)]]);
    }

    /** WhatsApp lines the saved key may use. */
    public function numbers(TenantContext $context): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => BridgeClient::forSettings(BridgeSettings::of($context->getOrFail()))->numbers()]);
    }
}
