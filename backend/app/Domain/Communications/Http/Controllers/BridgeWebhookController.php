<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Bridge\BridgeWebhook;
use App\Domain\Communications\Campaigns\BridgeCampaigns;
use App\Domain\Communications\Campaigns\RecipientStatus;
use App\Domain\Communications\Models\Campaign;
use App\Domain\Communications\Models\CampaignRecipient;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Pennant\Feature;

/**
 * Campaign events from Bridge (campaign.status, campaign.recipient.status), signed
 * with X-Avantu-Signature over "{X-Avantu-Timestamp}.{raw body}". Events are applied
 * as they come; the periodic sync reconciles anything missed or out of order.
 *
 * @tags Comunicaciones
 */
class BridgeWebhookController extends Controller
{
    public function __invoke(Request $request, string $tenantSlug, TenantContext $context): JsonResponse
    {
        $tenant = Tenant::query()->where('slug', $tenantSlug)->firstOrFail();
        $secret = BridgeSettings::of($tenant)->webhookSecret;
        abort_unless($secret !== null && BridgeWebhook::verify(
            $secret,
            (string) $request->header('X-Avantu-Timestamp', ''),
            $request->getContent(),
            (string) $request->header('X-Avantu-Signature', ''),
        ), 401);

        $json = json_decode($request->getContent(), true);
        abort_unless(is_array($json), 422);
        $events = array_is_list($json) ? $json : (is_array($json['items'] ?? null) ? $json['items'] : [$json]);

        return $context->run($tenant, function () use ($events): JsonResponse {
            abort_unless(Feature::active('b2c'), 404);
            $applied = 0;
            foreach (array_slice($events, 0, 500) as $event) {
                if (is_array($event) && $this->apply($event)) {
                    $applied++;
                }
            }

            return response()->json(['message' => 'accepted', 'applied' => $applied]);
        });
    }

    /** @param array<mixed> $event */
    private function apply(array $event): bool
    {
        $campaignId = $event['campaign_id'] ?? null;
        if (! is_string($campaignId) || $campaignId === '') {
            return false;
        }
        $campaign = Campaign::query()->where('bridge_campaign_id', $campaignId)->first();
        if ($campaign === null) {
            return false;
        }
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];

        if (($event['type'] ?? null) === 'campaign.status') {
            // apply() leaves out what the event does not carry, except the pause reason.
            BridgeCampaigns::applyItem($campaign, [...$data, 'pause_reason' => $data['pause_reason'] ?? $campaign->pause_reason]);

            return true;
        }
        if (($event['type'] ?? null) !== 'campaign.recipient.status') {
            return false;
        }
        $recipientId = is_string($event['recipient_id'] ?? null) ? $event['recipient_id'] : ($data['id'] ?? null);
        $recipients = $campaign->recipients()->where('is_holdout', false);
        $recipient = is_string($recipientId) ? (clone $recipients)->where('bridge_recipient_id', $recipientId)->first() : null;
        if ($recipient === null) {
            $key = RecipientStatus::addressKey(is_string($data['email'] ?? null) ? $data['email'] : (is_string($data['phone_number'] ?? null) ? $data['phone_number'] : null));
            $recipient = $key === null ? null : $recipients->get()->first(fn (CampaignRecipient $row) => RecipientStatus::addressKey($row->address) === $key);
        }
        if ($recipient === null) {
            return false;
        }

        return (new RecipientStatus)->apply($campaign, $recipient, [
            ...$data,
            'id' => $recipientId,
            'updated_at' => $data['updated_at'] ?? $event['occurred_at'] ?? null,
        ], force: false);
    }
}
