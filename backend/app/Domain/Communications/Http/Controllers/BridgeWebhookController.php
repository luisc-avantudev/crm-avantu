<?php

namespace App\Domain\Communications\Http\Controllers;

use App\Domain\Communications\Bridge\BridgeEmails;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Bridge\BridgeWebhook;
use App\Domain\Communications\Bridge\EmailOptOuts;
use App\Domain\Communications\Campaigns\BridgeCampaigns;
use App\Domain\Communications\Campaigns\RecipientStatus;
use App\Domain\Communications\Models\Campaign;
use App\Domain\Communications\Models\CampaignRecipient;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;

/**
 * Campaign and email events from Bridge, signed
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
        $emailId = $event['transactional_email_id'] ?? null;
        if (is_string($emailId) && $emailId !== '') {
            return $this->applyJourneyEmail($emailId, $event);
        }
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
        $type = $event['type'] ?? null;
        if ($type !== 'campaign.recipient.status' && ! (is_string($type) && str_starts_with($type, 'email.'))) {
            return false;
        }
        $recipientId = is_string($event['recipient_id'] ?? null) ? $event['recipient_id'] : ($data['id'] ?? null);
        $recipients = $campaign->recipients()->where('is_holdout', false);
        $recipient = Str::isUuid($recipientId) ? (clone $recipients)->where('bridge_recipient_id', $recipientId)->first() : null;
        if ($recipient === null) {
            $key = RecipientStatus::addressKey(is_string($data['email'] ?? null) ? $data['email'] : (is_string($data['phone_number'] ?? null) ? $data['phone_number'] : null));
            $recipient = $key === null ? null : $recipients->get()->first(fn (CampaignRecipient $row) => RecipientStatus::addressKey($row->address) === $key);
        }
        if ($type !== 'campaign.recipient.status') {
            return $this->applyInteraction($campaign, $recipient, (string) $type, $event);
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

    /**
     * An opt-out is applied at once. For the rest (opens, clicks, bounces) Bridge's
     * totals tell the automatic signals apart, so the next sync reads them again.
     *
     * @param  array<mixed>  $event
     */
    private function applyInteraction(Campaign $campaign, ?CampaignRecipient $recipient, string $type, array $event): bool
    {
        $campaign->forceFill(['tracking_checked_at' => null])->save();
        $reason = self::optOut($type);
        if ($reason === null || $recipient === null) {
            return $reason === null;
        }
        if ($type === 'email.unsubscribed' && $recipient->unsubscribed_at === null) {
            $recipient->forceFill(['unsubscribed_at' => self::time($event)->utc()])->save();
        } elseif ($type === 'email.unsubscribed') {
            return false;
        }

        return EmailOptOuts::withdraw($recipient->address, $recipient->contact_id, $reason, self::time($event)) > 0;
    }

    /** @param array<mixed> $event */
    private function applyJourneyEmail(string $emailId, array $event): bool
    {
        $message = CommunicationMessage::query()->where('channel', 'email')->where('provider_message_id', $emailId)->first();
        if ($message === null) {
            return false;
        }
        $type = (string) ($event['type'] ?? '');
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $reason = self::optOut($type);
        if ($reason !== null) {
            // A repeated event must not withdraw a consent given again later.
            if (($message->metadata['opted_out'] ?? null) === true) {
                return false;
            }
            $message->update(['metadata' => [...$message->metadata, 'opted_out' => true]]);

            return EmailOptOuts::withdraw($message->contact?->email, $message->contact_id, $reason, self::time($event)) > 0;
        }
        $changes = match ($type) {
            'email.transactional.status' => BridgeEmails::changes($message, $data),
            'email.delivered' => BridgeEmails::changes($message, ['status' => 'delivered']),
            // A temporary bounce may still be delivered.
            'email.bounced' => in_array($data['severity'] ?? null, ['permanent', 'hard'], true)
                ? BridgeEmails::changes($message, ['status' => 'failed', 'error' => 'El correo rebotó: la dirección no recibe mensajes.']) : [],
            default => [],
        };
        if ($changes === []) {
            return false;
        }
        $message->update($changes);

        return true;
    }

    private static function optOut(string $type): ?string
    {
        return match ($type) {
            'email.unsubscribed' => EmailOptOuts::UNSUBSCRIBED,
            'email.spam_reported' => EmailOptOuts::SPAM,
            default => null,
        };
    }

    /** @param array<mixed> $event */
    private static function time(array $event): Carbon
    {
        return is_string($event['occurred_at'] ?? null) && strtotime($event['occurred_at']) !== false ? Carbon::parse($event['occurred_at']) : now();
    }
}
