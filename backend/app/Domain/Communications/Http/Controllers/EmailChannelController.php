<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Support\EmailChannel;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The company's preferred email channel (SMTP or Mailrelay) and default sender.
 *
 * @tags Comunicaciones
 */
class EmailChannelController extends Controller
{
    use GuardsCommunications;

    public function show(TenantContext $context): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => EmailChannel::of($context->getOrFail())->toArray()]);
    }

    /** Saves the choice after checking in Bridge that the sender exists, is active and can send campaigns. */
    public function update(Request $request, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate([
            'provider' => ['required', Rule::in(EmailChannel::PROVIDERS)],
            // Mailrelay needs its account connected first; SMTP can be the choice before any sender exists.
            'profile_id' => ['nullable', 'uuid', 'required_if:provider,'.EmailChannel::MAILRELAY],
        ], ['profile_id.required_if' => 'Conecta una cuenta de Mailrelay y elígela como remitente para usar este canal.'], ['provider' => 'canal de correo', 'profile_id' => 'remitente']);
        $tenant = $context->getOrFail();
        $channel = new EmailChannel($data['provider'], $data['profile_id'] ?? null);
        if ($channel->profileId !== null) {
            $this->checkSender(BridgeClient::forSettings(BridgeSettings::of($tenant)), $channel);
        }
        EmailChannel::save($tenant, $channel);

        return response()->json(['data' => $channel->toArray()]);
    }

    private function checkSender(BridgeClient $client, EmailChannel $channel): void
    {
        $profile = collect((array) ($client->get($channel->profilesPath())['items'] ?? []))
            ->first(fn ($item) => is_array($item) && ($item['id'] ?? null) === $channel->profileId);
        $problem = match (true) {
            ! is_array($profile) => 'Ese remitente no existe en Bridge para el canal elegido.',
            ($profile['active'] ?? false) !== true => 'Ese remitente está inactivo. Actívalo antes de elegirlo.',
            $channel->provider === EmailChannel::MAILRELAY && ($profile['marketing_enabled'] ?? null) === false => 'Esa cuenta de Mailrelay no tiene habilitadas las campañas.',
            default => null,
        };
        if ($problem !== null) {
            throw ValidationException::withMessages(['profile_id' => $problem]);
        }
    }
}
