<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The tenant's Bridge API key. It is checked against Bridge before saving,
 * stored encrypted and never returned: the API only shows its last characters.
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

    /** Saves a new key after Bridge accepts it, and returns the lines it may use. */
    public function update(Request $request, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate(['api_key' => ['required', 'string', 'min:8', 'max:512', 'regex:/^\S+$/']], [], ['api_key' => 'clave API']);
        $numbers = BridgeClient::forKey($data['api_key'])->numbers();
        $settings = new BridgeSettings($data['api_key'], now()->toIso8601String());
        BridgeSettings::save($context->getOrFail(), $settings);

        return response()->json(['data' => [...$settings->toPublicArray(), 'numbers' => $numbers]]);
    }

    public function destroy(TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        BridgeSettings::save($context->getOrFail(), null);

        return response()->json(['data' => BridgeSettings::of($context->getOrFail())->toPublicArray()]);
    }

    /** WhatsApp lines the saved key may use. */
    public function numbers(TenantContext $context): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => BridgeClient::forSettings(BridgeSettings::of($context->getOrFail()))->numbers()]);
    }
}
