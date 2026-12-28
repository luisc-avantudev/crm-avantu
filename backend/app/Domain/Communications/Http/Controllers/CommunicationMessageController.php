<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Actions\MaterializeDueJourneys;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Jobs\DeliverCommunicationMessage;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Communications\Support\EmailChannel;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** @tags Comunicaciones */
class CommunicationMessageController extends Controller
{
    use GuardsCommunications;

    /**
     * The message log, newest first.
     *
     * @return LengthAwarePaginator<int, CommunicationMessage>
     */
    public function index(Request $request): LengthAwarePaginator
    {
        $this->guard();
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(CommunicationMessage::STATUSES)],
            'channel' => ['sometimes', Rule::in(CommunicationSettings::CHANNELS)],
            'account_id' => ['sometimes', 'integer'],
        ]);

        return CommunicationMessage::query()
            ->with(['account:id,name', 'contact:id,first_name,last_name', 'journey:id,name', 'product:id,name'])
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['channel'] ?? null, fn ($query, string $channel) => $query->where('channel', $channel))
            ->when($filters['account_id'] ?? null, fn ($query, int $account) => $query->where('account_id', $account))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(50);
    }

    /** Runs the daily scheduling now. */
    public function dispatchDue(MaterializeDueJourneys $materialize): JsonResponse
    {
        $this->guard(manage: true);

        return response()->json(['data' => ['queued' => $materialize->handle()]]);
    }

    public function retry(CommunicationMessage $message, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        if ($message->status !== 'failed') {
            throw ValidationException::withMessages(['message' => 'Solo se pueden reintentar mensajes fallidos.']);
        }
        $settings = CommunicationSettings::of($context->getOrFail());
        $throughBridge = match ($message->channel) {
            'whatsapp' => BridgeSettings::of($context->getOrFail())->configured(),
            'email' => EmailChannel::forJourneys($context->getOrFail()) !== null,
            default => false,
        };
        if (! $settings->live() || (! $throughBridge && ! $settings->gatewayConfigured())) {
            throw ValidationException::withMessages(['gateway' => $message->channel === 'email'
                ? 'Desactiva el modo de prueba y elige el remitente de correo por defecto antes de reintentar.'
                : 'Desactiva el modo de prueba y configura el gateway antes de reintentar.']);
        }
        $message->update(['status' => 'queued', 'error' => null]);
        DeliverCommunicationMessage::dispatch($message->id);

        return response()->json(['data' => $message->refresh()]);
    }
}
