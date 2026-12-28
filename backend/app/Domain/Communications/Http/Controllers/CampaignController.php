<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Bridge\EmailOptOuts;
use App\Domain\Communications\Campaigns\CampaignResults;
use App\Domain\Communications\Campaigns\EmailHtml;
use App\Domain\Communications\Campaigns\EmailTracking;
use App\Domain\Communications\Campaigns\HostedImages;
use App\Domain\Communications\Campaigns\RecipientStatus;
use App\Domain\Communications\Campaigns\SaveCampaign;
use App\Domain\Communications\Campaigns\SyncCampaigns;
use App\Domain\Communications\Http\Concerns\GuardsCommunications;
use App\Domain\Communications\Http\Requests\CampaignRequest;
use App\Domain\Communications\Http\Resources\CampaignResource;
use App\Domain\Communications\Models\Campaign;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Campaigns sent through Bridge: list, create and edit drafts, preview the cost,
 * send (never in test mode), cancel and resume. Bridge owns status and results;
 * opening a campaign refreshes the local copy, and when Bridge does not answer the
 * local copy is shown with the time of its last sync.
 *
 * @tags Comunicaciones
 */
class CampaignController extends Controller
{
    use GuardsCommunications;

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->guard();
        $data = $request->validate([
            'channel' => ['sometimes', 'nullable', Rule::in(Campaign::CHANNELS)],
            'status' => ['sometimes', 'nullable', Rule::in(Campaign::STATUSES)],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'search' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);

        $campaigns = Campaign::query()
            ->when($data['channel'] ?? null, fn ($query, $channel) => $query->where('channel', $channel))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', $from.' 00:00:00'))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->where('created_at', '<=', $to.' 23:59:59'))
            ->when($data['search'] ?? null, fn ($query, $search) => $query->where('name', 'ilike', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%'))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(25);

        return CampaignResource::collection($campaigns);
    }

    /** The campaign, refreshed from Bridge when it is still moving. */
    public function show(Campaign $campaign, SaveCampaign $save): JsonResponse
    {
        $this->guard();
        $stale = false;
        $moving = in_array($campaign->status, Campaign::ACTIVE, true);
        if ($campaign->bridge_campaign_id !== null && ($moving || SyncCampaigns::moving($campaign) || EmailTracking::measuring($campaign))) {
            try {
                $bridge = $save->bridge();
                $bridge->refresh($campaign);
                // Recipients' results are read at most every two minutes when the campaign is opened.
                if ($campaign->sent_at !== null && ($campaign->recipients_synced_at === null || $campaign->recipients_synced_at->lt(now()->subMinutes(2)))) {
                    $bridge->syncRecipients($campaign);
                    $bridge->syncTracking($campaign);
                }
            } catch (BridgeError) {
                $stale = true;
            }
        }

        return response()->json(['data' => new CampaignResource($campaign->refresh()), 'meta' => ['stale' => $stale]]);
    }

    public function store(CampaignRequest $request, SaveCampaign $save): JsonResponse
    {
        $this->guard(manage: true);
        ['campaign' => $campaign, 'preview' => $preview] = $save->handle(null, $request->content(), $request->audience(), $request->user()?->id);

        return response()->json(['data' => new CampaignResource($campaign->refresh()), 'preview' => $preview], 201);
    }

    public function update(CampaignRequest $request, Campaign $campaign, SaveCampaign $save): JsonResponse
    {
        $this->guard(manage: true);
        ['preview' => $preview] = $save->handle($campaign, $request->content(), $request->audience(), $request->user()?->id);

        return response()->json(['data' => new CampaignResource($campaign->refresh()), 'preview' => $preview]);
    }

    /**
     * Bridge's cleanup of the visual editor's HTML, to show how the email will look
     * and which images it drops. Creates nothing in Bridge. For Mailrelay (`mailrelay`)
     * the images are published first, as they will be when it is sent.
     */
    public function emailContent(Request $request, SaveCampaign $save, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate(['html' => ['required', 'string', 'max:'.EmailHtml::MAX_LENGTH], 'mailrelay' => ['sometimes', 'boolean']]);
        $mailrelay = (bool) ($data['mailrelay'] ?? false);
        $problems = EmailHtml::problems($data['html']);

        $html = $mailrelay && $problems === [] ? HostedImages::publish($context->getOrFail(), $data['html']) : $data['html'];

        return response()->json(['data' => [...$save->bridge()->normalizeHtml($html, $mailrelay), 'problems' => $problems]]);
    }

    /** Bridge's preview: recipients, segments (SMS) and estimated cost. */
    public function preview(Campaign $campaign, SaveCampaign $save): JsonResponse
    {
        $this->guard();

        return response()->json(['data' => $save->bridge()->preview($campaign), 'campaign' => new CampaignResource($campaign->refresh())]);
    }

    /** Sends the campaign. Needs the explicit confirmation, live sending and, for SMS, the budget. */
    public function send(Request $request, Campaign $campaign, SaveCampaign $save, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate([
            'confirm' => ['required', 'accepted'],
            'name' => ['required', 'string', Rule::in([$campaign->name])],
            'budget' => [$campaign->channel === 'sms' ? 'required' : 'prohibited', 'nullable', 'regex:/^[0-9]+(\.[0-9]{1,2})?$/'],
            // Email: the tracking_revision of the preview the person reviewed.
            'tracking_revision' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ], ['name.in' => 'Escribe el nombre exacto de la campaña para confirmar el envío.']);

        $settings = CommunicationSettings::of($context->getOrFail());
        if (! $settings->live()) {
            throw new BridgeError('El modo de prueba está activo o los envíos están apagados: la campaña no se envía. Cámbialo en Ajustes de envío.', 409);
        }
        if (! $campaign->editable() || $campaign->recipient_count === 0) {
            throw new BridgeError('Esta campaña ya se envió o no tiene destinatarios.', 409);
        }
        $withdrawn = EmailOptOuts::withdrawnSince($campaign);
        if ($withdrawn > 0) {
            throw new BridgeError(($withdrawn === 1 ? 'Una persona de la lista retiró' : "{$withdrawn} personas de la lista retiraron").' su consentimiento después de crear la campaña. Edítala y guárdala de nuevo para sacarlas de la lista.', 409);
        }
        $bridge = $save->bridge();
        $preview = $bridge->preview($campaign);
        if ($preview['email_audience_error'] !== null) {
            throw new BridgeError('No se pudo revisar el grupo de Mailrelay: '.$preview['email_audience_error'], 409);
        }
        if (($preview['email_audience']['eligible'] ?? null) === 0) {
            throw new BridgeError('Ningún destinatario está activo en el grupo de Mailrelay elegido. Agrégalos al grupo o elige otro.', 409);
        }
        if (! $preview['send_enabled']) {
            throw new BridgeError('Bridge todavía no permite enviar esta campaña. Revisa la vista previa.', 409);
        }
        $reviewed = isset($data['tracking_revision']) ? (int) $data['tracking_revision'] : $preview['tracking_revision'];
        if ($campaign->channel === 'email' && $reviewed !== $preview['tracking_revision']) {
            throw new BridgeError('Las preferencias de seguimiento cambiaron después de abrir la campaña. Revisa qué se va a medir y confirma de nuevo.', 409);
        }
        $bridge->send($campaign, isset($data['budget']) ? (string) $data['budget'] : null, $reviewed);
        $campaign->forceFill(['sent_by' => $request->user()?->id, 'sent_at' => now()])->save();

        return response()->json(['data' => new CampaignResource($campaign->refresh())]);
    }

    public function cancel(Campaign $campaign, SaveCampaign $save): JsonResponse
    {
        $this->guard(manage: true);
        $save->bridge()->cancel($campaign);

        return response()->json(['data' => new CampaignResource($campaign->refresh())]);
    }

    /** Resumes a paused SMS campaign, with a new budget. */
    public function resume(Request $request, Campaign $campaign, SaveCampaign $save): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate([
            'confirm' => ['required', 'accepted'],
            'budget' => ['nullable', 'regex:/^[0-9]+(\.[0-9]{1,2})?$/'],
        ]);
        if ($campaign->status !== 'paused' || $campaign->channel !== 'sms') {
            throw new BridgeError('Solo se puede reanudar una campaña de SMS pausada.', 409);
        }
        $save->bridge()->resume($campaign, isset($data['budget']) ? (string) $data['budget'] : null);

        return response()->json(['data' => new CampaignResource($campaign->refresh())]);
    }

    /**
     * Sends again the emails that were surely refused, never the accepted or uncertain
     * ones. `revision` and `count` are the `email_retry` the person reviewed.
     */
    public function retry(Request $request, Campaign $campaign, SaveCampaign $save, TenantContext $context): JsonResponse
    {
        $this->guard(manage: true);
        $data = $request->validate([
            'confirm' => ['required', 'accepted'],
            'revision' => ['required', 'string', 'regex:/^[0-9]+$/'],
            'count' => ['required', 'integer', 'min:1'],
        ]);
        if ($campaign->channel !== 'email' || $campaign->sent_at === null) {
            throw new BridgeError('Solo se pueden reintentar campañas de correo ya enviadas.', 409);
        }
        if (! CommunicationSettings::of($context->getOrFail())->live()) {
            throw new BridgeError('El modo de prueba está activo o los envíos están apagados: no se reintenta. Cámbialo en Ajustes de envío.', 409);
        }
        // Bridge builds the retry, so it has to know who opted out before sending.
        $settings = BridgeSettings::of($context->getOrFail());
        if (EmailOptOuts::withdrawnSince($campaign) > 0) {
            EmailOptOuts::register($settings);
            if (EmailOptOuts::pending($settings) > 0) {
                throw new BridgeError('Hay bajas de correo que Bridge todavía no registra, y el reintento podría escribirle a alguien que la pidió. Intenta de nuevo en unos minutos.', 409);
            }
        }
        $bridge = $save->bridge();
        try {
            $bridge->retry($campaign, $data['revision'], (int) $data['count']);
        } catch (BridgeError $error) {
            if ($error->httpStatus !== 409) {
                throw $error;
            }
            $bridge->refresh($campaign);
            throw new BridgeError('Los rechazos cambiaron desde que abriste la campaña, o ya no se pueden reintentar. Revisa el número y confirma de nuevo.', 409, previous: $error);
        }

        return response()->json(['data' => new CampaignResource($campaign->refresh())]);
    }

    /**
     * How the messages went and whether recipients bought more than the control
     * group in the `days` after sending (default 14).
     */
    public function results(Request $request, Campaign $campaign, CampaignResults $results): JsonResponse
    {
        $this->guard();
        $data = $request->validate(['days' => ['sometimes', 'integer', 'min:1', 'max:90']]);

        return response()->json(['data' => $results->handle($campaign, (int) ($data['days'] ?? CampaignResults::DEFAULT_DAYS))]);
    }

    /** Who is in the audience snapshot (recipients and control group), with each result from Bridge. */
    public function recipients(Request $request, Campaign $campaign): JsonResponse
    {
        $this->guard();
        $holdout = $request->boolean('holdout');
        $page = $campaign->recipients()
            ->leftJoin('accounts', fn ($join) => $join->on('accounts.id', '=', 'campaign_recipients.account_id')->on('accounts.tenant_id', '=', 'campaign_recipients.tenant_id'))
            ->where('campaign_recipients.is_holdout', $holdout)
            ->orderBy('campaign_recipients.row_number')->orderBy('campaign_recipients.id')
            ->select(['campaign_recipients.*', 'accounts.name as account_name'])
            ->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn ($row) => [
                'id' => $row->id,
                'account_id' => $row->account_id,
                'account_name' => $row->getAttribute('account_name'),
                'address' => $row->address,
                'status' => $row->status,
                'status_label' => RecipientStatus::label($row->status),
                'provider_status' => $row->provider_status,
                'status_at' => $row->status_at?->toIso8601String(),
                'opens' => $row->opens,
                'clicks' => $row->clicks,
                'unsubscribed_at' => $row->unsubscribed_at?->toIso8601String(),
                'charged_cost' => $row->charged_cost,
                'error' => $row->error,
                'values' => $row->values,
            ]),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** The recipients file that was sent to Bridge. */
    public function csv(Campaign $campaign): StreamedResponse
    {
        $this->guard(manage: true);
        abort_if($campaign->csv_path === null || ! Storage::disk('local')->exists($campaign->csv_path), 404);

        return Storage::disk('local')->download($campaign->csv_path, 'campana-'.$campaign->id.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
