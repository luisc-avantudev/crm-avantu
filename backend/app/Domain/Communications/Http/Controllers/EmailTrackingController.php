<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Campaigns\EmailTracking;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Whether the company's emails measure opens and clicks, and for how many days.
 * Bridge keeps the preferences; the CRM stores nothing. Each save carries the
 * revision that was read, so two people cannot overwrite each other.
 *
 * @tags Comunicaciones
 */
class EmailTrackingController extends Controller
{
    use GuardsCommunications;

    private const PATH = '/email-tracking-settings';

    public function show(TenantContext $context): JsonResponse
    {
        $this->guard();

        return $this->respond($this->client($context)->get(self::PATH));
    }

    public function update(Request $request, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate([
            'opens' => ['required', 'boolean'],
            'clicks' => ['required', 'boolean'],
            'window_days' => ['required', 'integer', Rule::in(EmailTracking::WINDOWS)],
            'revision' => ['required', 'integer', 'min:0'],
        ], [], ['opens' => 'aperturas', 'clicks' => 'clics', 'window_days' => 'días de medición', 'revision' => 'revisión']);

        try {
            $json = $this->client($context)->patch(self::PATH, [
                'opens' => (bool) $data['opens'],
                'clicks' => (bool) $data['clicks'],
                'window_days' => (int) $data['window_days'],
                'revision' => (int) $data['revision'],
            ]);
        } catch (BridgeError $error) {
            throw $error->httpStatus === 409
                ? new BridgeError('Alguien cambió estas preferencias mientras las editabas. Revisa los valores actuales y guarda de nuevo.', 409, previous: $error)
                : $error;
        }

        return $this->respond($json);
    }

    private function client(TenantContext $context): BridgeClient
    {
        return BridgeClient::forSettings(BridgeSettings::of($context->getOrFail()));
    }

    /** @param array<mixed> $json */
    private function respond(array $json): JsonResponse
    {
        $settings = EmailTracking::policy($json['item'] ?? $json);
        if ($settings === null) {
            throw new BridgeError('Bridge no devolvió las preferencias de seguimiento.');
        }

        return response()->json(['data' => $settings]);
    }
}
