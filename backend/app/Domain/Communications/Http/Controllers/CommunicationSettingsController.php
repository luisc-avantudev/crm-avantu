<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The tenant's relay credentials. They are stored encrypted and never returned:
 * the API only says whether they are configured.
 *
 * @tags Comunicaciones
 */
class CommunicationSettingsController extends Controller
{
    use GuardsCommunications;

    public function show(TenantContext $context): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => CommunicationSettings::of($context->getOrFail())->toPublicArray()]);
    }

    public function update(Request $request, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'test_mode' => ['required', 'boolean'],
            'weekly_frequency_cap' => ['required', 'integer', 'min:1', 'max:20'],
            'gateway' => ['sometimes', 'array:endpoint,token,from'],
            'gateway.endpoint' => ['nullable', 'url:https', 'max:2048'],
            'gateway.token' => ['nullable', 'string', 'max:2048'],
            'gateway.from' => ['nullable', 'string', 'max:255'],
        ]);
        $tenant = $context->getOrFail();
        $current = CommunicationSettings::of($tenant);

        // An empty value keeps the stored one: the token is never sent back to the browser.
        $gateway = $current->gateway;
        foreach ($data['gateway'] ?? [] as $key => $value) {
            if (filled($value)) {
                $gateway[$key] = $value;
            }
        }
        $next = new CommunicationSettings($data['enabled'], $data['test_mode'], $data['weekly_frequency_cap'], $gateway);
        // Live sending needs a way out: the message gateway (journeys) or Bridge (campaigns).
        if ($next->live() && ! $next->gatewayConfigured() && ! BridgeSettings::of($tenant)->configured()) {
            throw ValidationException::withMessages(['enabled' => 'Configura el gateway de mensajes o conecta la empresa con Bridge antes de activar los envíos.']);
        }
        $this->save($tenant, $next);

        return response()->json(['data' => $next->toPublicArray()]);
    }

    /** Generates a new webhook signing secret and shows it this one time. */
    public function rotateWebhookSecret(TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $tenant = $context->getOrFail();
        $current = CommunicationSettings::of($tenant);
        $secret = Str::random(64);
        $this->save($tenant, new CommunicationSettings($current->enabled, $current->testMode, $current->weeklyCap, [...$current->gateway, 'webhook_secret' => $secret]));

        return response()->json(['data' => ['webhook_secret' => $secret]]);
    }

    private function save(Tenant $tenant, CommunicationSettings $settings): void
    {
        $tenant->settings = [...($tenant->settings ?? []), 'communications' => $settings->toStorage()];
        $tenant->save();
    }
}
