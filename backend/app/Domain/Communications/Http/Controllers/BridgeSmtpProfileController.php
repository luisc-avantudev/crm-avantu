<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Http\Requests\BridgeSmtpProfileRequest;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Email senders (SMTP profiles) of the tenant in Bridge. Bridge is the source
 * of truth: the CRM stores none of them, and passwords go straight to Bridge.
 * Bridge has no delete; a profile is turned off with `active: false`.
 *
 * @tags Comunicaciones
 */
class BridgeSmtpProfileController extends Controller
{
    use GuardsCommunications;

    private const FIELDS = ['id', 'name', 'host', 'port', 'username', 'from_email', 'from_name', 'active', 'verification_status', 'verification_error'];

    public function index(TenantContext $context): JsonResponse
    {
        $this->guard();
        $items = $this->client($context)->get('/smtp-profiles')['items'] ?? [];

        return response()->json(['data' => array_values(array_map($this->present(...), array_filter((array) $items, 'is_array')))]);
    }

    public function store(BridgeSmtpProfileRequest $request, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $item = $this->client($context)->post('/smtp-profiles', $request->payload())['item'] ?? [];

        return response()->json(['data' => $this->present((array) $item)], 201);
    }

    public function update(BridgeSmtpProfileRequest $request, TenantContext $context, string $profile): JsonResponse
    {
        $this->guard(manage: true);
        $item = $this->client($context)->patch('/smtp-profiles/'.$profile, $request->payload())['item'] ?? [];

        return response()->json(['data' => $this->present((array) $item)]);
    }

    /** Asks Bridge to check TLS and login without sending mail; the result arrives later in the list. */
    public function verify(TenantContext $context, string $profile): JsonResponse
    {
        $this->guard(manage: true);
        $item = $this->client($context)->post('/smtp-profiles/'.$profile.'/verify')['item'] ?? [];

        return response()->json(['data' => $this->present((array) $item)], 202);
    }

    private function client(TenantContext $context): BridgeClient
    {
        return BridgeClient::forSettings(BridgeSettings::of($context->getOrFail()));
    }

    /**
     * Only the documented fields, so nothing else Bridge may add reaches the browser.
     *
     * @param  array<mixed>  $item
     * @return array<string, mixed>
     */
    private function present(array $item): array
    {
        return array_intersect_key($item, array_flip(self::FIELDS)) + array_fill_keys(self::FIELDS, null);
    }
}
