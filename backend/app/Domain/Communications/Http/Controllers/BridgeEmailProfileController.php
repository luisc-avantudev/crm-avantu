<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Http\Requests\BridgeEmailProfileRequest;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mailrelay accounts of the tenant in Bridge. Bridge is the source of truth: the
 * CRM stores none of them, and the Mailrelay API key goes straight to Bridge.
 * Bridge has no delete; a profile is turned off with `active: false`.
 *
 * @tags Comunicaciones
 */
class BridgeEmailProfileController extends Controller
{
    use GuardsCommunications;

    private const FIELDS = ['id', 'account_host', 'name', 'from_email', 'from_name', 'marketing_enabled', 'transactional_enabled', 'active'];

    private const CHECKS = ['key', 'marketing', 'transactional', 'send_permission'];

    public function index(TenantContext $context): JsonResponse
    {
        $this->guard();
        $items = $this->client($context)->get('/email-profiles')['items'] ?? [];

        return response()->json(['data' => array_values(array_map($this->present(...), array_filter((array) $items, 'is_array')))]);
    }

    public function store(BridgeEmailProfileRequest $request, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $item = $this->client($context)->post('/email-profiles', ['provider' => 'mailrelay', ...$request->payload()])['item'] ?? [];

        return response()->json(['data' => $this->present((array) $item)], 201);
    }

    public function update(BridgeEmailProfileRequest $request, TenantContext $context, string $profile): JsonResponse
    {
        $this->guard(manage: true);
        $item = $this->client($context)->patch('/email-profiles/'.$profile, $request->payload())['item'] ?? [];

        return response()->json(['data' => $this->present((array) $item)]);
    }

    /** Checks the Mailrelay key and what it may read, without sending mail. The result comes in this answer. */
    public function verify(TenantContext $context, string $profile): JsonResponse
    {
        $this->guard(manage: true);
        $item = $this->client($context)->post('/email-profiles/'.$profile.'/verify')['item'] ?? [];

        return response()->json(['data' => $this->present((array) $item)]);
    }

    /** Contact groups of the Mailrelay account, one page at a time. */
    public function audiences(Request $request, TenantContext $context, string $profile): JsonResponse
    {
        $this->guard();
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $json = $this->client($context)->get('/email-profiles/'.$profile.'/audiences', ['page' => (int) ($data['page'] ?? 1)]);
        $groups = [];
        foreach ((array) ($json['items'] ?? []) as $item) {
            if (is_array($item) && is_numeric($item['id'] ?? null)) {
                $groups[] = ['id' => (int) $item['id'], 'name' => is_scalar($item['name'] ?? null) ? (string) $item['name'] : (string) $item['id']];
            }
        }

        return response()->json(['data' => $groups, 'meta' => ['next_page' => is_numeric($json['next_page'] ?? null) ? (int) $json['next_page'] : null]]);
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
        $checks = is_array($item['verification'] ?? null) ? $item['verification'] : [];

        return [
            ...array_fill_keys(self::FIELDS, null),
            ...array_intersect_key($item, array_flip(self::FIELDS)),
            'verification' => array_filter(array_intersect_key($checks, array_flip(self::CHECKS)), fn ($value) => is_string($value) && $value !== '') ?: null,
        ];
    }
}
