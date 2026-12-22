<?php

namespace App\Domain\Admin\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\WhatsApp\BridgeLineConnection;
use App\Domain\Communications\WhatsApp\ChatwootClient;
use App\Domain\Communications\WhatsApp\ChatwootError;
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
 * connection is checked against Chatwoot or Bridge before saving; the token is
 * stored encrypted and never returned. Bridge uses the key the company already has.
 *
 * @tags Superadmin
 */
class TenantWhatsAppController extends Controller
{
    public function __construct(private readonly BridgeLineConnection $bridge) {}

    public function show(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => WhatsAppSettings::toAdminArray($tenant)]);
    }

    /** Tests the access and lists the inboxes to choose from. Saves nothing. */
    public function inboxes(Request $request, Tenant $tenant): JsonResponse
    {
        $data = $request->validate($this->accessRules(), [], $this->names());

        return response()->json(['data' => $this->availableInboxes($data, $this->token($data, $tenant))]);
    }

    /** The WhatsApp lines of the company's saved Bridge key, to choose the one it answers. */
    public function lines(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => array_map(
            fn (array $number): array => ['id' => $number['id'], 'name' => $number['name'], 'phone' => $number['phone']],
            BridgeClient::forSettings(BridgeSettings::of($tenant))->numbers(),
        )]);
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $provider = $request->validate(['provider' => ['required', Rule::in([WhatsAppSettings::CHATWOOT, WhatsAppSettings::BRIDGE])]])['provider'];
        if ($provider === WhatsAppSettings::BRIDGE) {
            $line = $request->validate(['phone_number_id' => ['required', 'string', 'max:60']], [], ['phone_number_id' => 'línea']);
            $this->bridge->connect($tenant, $line['phone_number_id']);

            return response()->json(['data' => WhatsAppSettings::toAdminArray($tenant)]);
        }
        $data = $request->validate([
            ...$this->accessRules(),
            'inbox_id' => ['required', 'integer', 'min:1'],
        ], [], $this->names());
        $token = $this->token($data, $tenant);
        $inbox = collect($this->availableInboxes($data, $token))->firstWhere('id', (int) $data['inbox_id']);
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
        $this->bridge->release($tenant);
        WhatsAppSettings::save($tenant, $settings);

        return response()->json(['data' => WhatsAppSettings::toAdminArray($tenant)]);
    }

    /** Leaves the company without a provider and forgets the token. Chatwoot and the Bridge key are not touched. */
    public function destroy(Tenant $tenant): JsonResponse
    {
        $this->bridge->release($tenant);
        WhatsAppSettings::save($tenant, null);

        return response()->json(['data' => WhatsAppSettings::toAdminArray($tenant)]);
    }

    /**
     * The account's inboxes. When Chatwoot refuses, it is asked which accounts
     * the token does have, so the error lands on the field that is wrong.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{id: int, name: string, phone: string|null, is_whatsapp: bool}>
     */
    private function availableInboxes(array $data, string $token): array
    {
        $client = new ChatwootClient($data['base_url'], (int) $data['account_id'], $token);
        try {
            return $client->inboxes();
        } catch (ChatwootError $error) {
            if (! in_array($error->upstreamStatus, [401, 404], true)) {
                throw $error;
            }
        }
        try {
            $accounts = $client->accounts();
        } catch (ChatwootError $error) {
            throw match ($error->upstreamStatus) {
                401 => ValidationException::withMessages(['token' => 'Chatwoot no reconoce este token. Cópialo de nuevo desde la configuración del perfil.']),
                404 => ValidationException::withMessages(['base_url' => 'En esa dirección no responde Chatwoot. Revisa la URL.']),
                default => $error,
            };
        }
        if ($accounts === []) {
            throw ValidationException::withMessages(['token' => 'El usuario de este token no pertenece a ninguna cuenta de Chatwoot.']);
        }
        if (in_array((int) $data['account_id'], array_column($accounts, 'id'), true)) {
            throw new ChatwootError('Chatwoot reconoce el token y la cuenta, pero no dejó ver las bandejas. Revisa los permisos de ese usuario.', 422);
        }
        $options = implode(', ', array_map(fn (array $account): string => "{$account['id']} ({$account['name']})", array_slice($accounts, 0, 5)));

        throw ValidationException::withMessages(['account_id' => "Esta cuenta no existe o el token no tiene acceso. Puedes usar: {$options}."]);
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
