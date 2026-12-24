<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Support\EmailChannel;
use App\Domain\Communications\WhatsApp\BridgeLine;
use App\Domain\Communications\WhatsApp\BridgeLineConnection;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Superadmin: a company's Bridge API key. Only the platform administrator sets
 * it; inside the company it can only be seen as connected or not. The key is
 * checked against Bridge before saving, stored encrypted and never returned.
 *
 * @tags Superadmin
 */
class TenantBridgeController extends Controller
{
    public function show(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => BridgeSettings::of($tenant)->toPublicArray()]);
    }

    /** Saves a new key after Bridge accepts it, and returns the WhatsApp lines it may use. */
    public function update(Request $request, Tenant $tenant, BridgeLineConnection $line): JsonResponse
    {
        $data = $request->validate(['api_key' => ['required', 'string', 'min:8', 'max:512', 'regex:/^\S+$/']], [], ['api_key' => 'clave API']);
        $numbers = BridgeClient::forKey($data['api_key'])->numbers();
        $settings = new BridgeSettings($data['api_key'], now()->toIso8601String());
        $sameKey = BridgeSettings::of($tenant)->apiKey === $settings->apiKey;
        $line->changeKey($tenant, $settings, $numbers);
        if (! $sameKey) {
            EmailChannel::forgetSender($tenant);
        }

        return response()->json(['data' => [...$settings->toPublicArray(), 'numbers' => $numbers]]);
    }

    public function destroy(Tenant $tenant): JsonResponse
    {
        abort_if(BridgeLine::of($tenant) !== null, 422, 'La empresa atiende sus conversaciones con esta clave. Cambia primero el proveedor en la pestaña WhatsApp.');
        BridgeSettings::save($tenant, null);
        EmailChannel::forgetSender($tenant);

        return response()->json(['data' => BridgeSettings::of($tenant->refresh())->toPublicArray()]);
    }
}
