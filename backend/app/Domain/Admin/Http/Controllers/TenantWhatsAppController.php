<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Communications\WhatsApp\ChatwootClient;
use App\Domain\Communications\WhatsApp\WhatsAppSettings;
use App\Domain\Integrations\Support\SafeUrl;
use App\Domain\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Superadmin: which service handles a company's WhatsApp conversations. The
 * connection is checked against Chatwoot before saving; the token is stored
 * encrypted and never returned.
 *
 * @tags Superadmin
 */
class TenantWhatsAppController extends Controller
{
    public function show(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => WhatsAppSettings::toAdminArray(WhatsAppSettings::of($tenant))]);
    }

    /** Tests the access and lists the inboxes to choose from. Saves nothing. */
    public function inboxes(Request $request, Tenant $tenant): JsonResponse
    {
        $data = $request->validate($this->accessRules(), [], $this->names());

        return response()->json(['data' => (new ChatwootClient($data['base_url'], (int) $data['account_id'], $this->token($data, $tenant)))->inboxes()]);
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in([WhatsAppSettings::CHATWOOT])],
            ...$this->accessRules(),
            'inbox_id' => ['required', 'integer', 'min:1'],
        ], [], $this->names());
        $token = $this->token($data, $tenant);
        $inbox = collect((new ChatwootClient($data['base_url'], (int) $data['account_id'], $token))->inboxes())->firstWhere('id', (int) $data['inbox_id']);
        if ($inbox === null) {
            throw ValidationException::withMessages(['inbox_id' => 'Esa bandeja no existe en la cuenta de Chatwoot.']);
        }
        $settings = new WhatsAppSettings(
            baseUrl: WhatsAppSettings::normalizeUrl($data['base_url']),
            accountId: (int) $data['account_id'],
            token: $token,
            inboxId: $inbox['id'],
            inboxName: $inbox['name'],
            phone: $inbox['phone'],
            connectedAt: now()->toIso8601String(),
        );
        WhatsAppSettings::save($tenant, $settings);

        return response()->json(['data' => WhatsAppSettings::toAdminArray($settings)]);
    }

    /** Leaves the company without a provider and forgets the token. Chatwoot is not touched. */
    public function destroy(Tenant $tenant): JsonResponse
    {
        WhatsAppSettings::save($tenant, null);

        return response()->json(['data' => WhatsAppSettings::toAdminArray(null)]);
    }

    /** @return array<string, list<mixed>> */
    private function accessRules(): array
    {
        return [
            'base_url' => ['required', 'string', 'max:255', 'url:https', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ($problem = SafeUrl::problem($value)) !== null) {
                    $fail($problem);
                } elseif (is_string($value) && trim((string) parse_url($value, PHP_URL_PATH), '/') !== '') {
                    $fail('Escribe solo la dirección de Chatwoot, sin /app ni nada después.');
                } elseif (is_string($value) && (str_contains($value, '?') || str_contains($value, '#'))) {
                    $fail('Escribe solo la dirección de Chatwoot, sin parámetros.');
                }
            }],
            'account_id' => ['required', 'integer', 'min:1'],
            'token' => ['nullable', 'string', 'max:512', 'regex:/^\S+$/'],
        ];
    }

    /** @return array<string, string> */
    private function names(): array
    {
        return ['base_url' => 'URL de Chatwoot', 'account_id' => 'número de cuenta', 'token' => 'token de acceso', 'inbox_id' => 'bandeja'];
    }

    /**
     * The token typed now, or the saved one when it is left blank. The saved
     * token is only reused with the server it was given for.
     *
     * @param  array<string, mixed>  $data
     */
    private function token(array $data, Tenant $tenant): string
    {
        if (is_string($data['token'] ?? null)) {
            return $data['token'];
        }
        $saved = WhatsAppSettings::of($tenant);
        if ($saved === null || $saved->baseUrl !== WhatsAppSettings::normalizeUrl($data['base_url'])) {
            throw ValidationException::withMessages(['token' => 'Escribe el token de acceso.']);
        }

        return $saved->token;
    }
}
