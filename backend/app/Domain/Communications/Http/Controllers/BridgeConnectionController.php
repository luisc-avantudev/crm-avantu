<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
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

        return response()->json(['data' => BridgeSettings::of($context->getOrFail())->toPublicArray()]);
    }

    /** WhatsApp lines the saved key may use. */
    public function numbers(TenantContext $context): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => BridgeClient::forSettings(BridgeSettings::of($context->getOrFail()))->numbers()]);
    }
}
