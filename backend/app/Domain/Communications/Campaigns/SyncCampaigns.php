<?php

namespace App\Domain\Communications\Campaigns;

use App\Domain\Communications\Bridge\BridgeClient;
use App\Domain\Communications\Bridge\BridgeError;
use App\Domain\Communications\Bridge\BridgeSettings;
use App\Domain\Communications\Models\Campaign;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;

/**
 * Keeps the local copy of the company's campaigns in step with Bridge, which owns
 * their status and results: campaigns still moving, and finished ones for three
 * days after sending (late delivery and read receipts). Emails that still measure
 * opens and clicks are read every hour until their window closes.
 */
final class SyncCampaigns
{
    public const RECENT_DAYS = 3;

    public function __construct(private readonly TenantContext $context) {}

    /** @return array{synced: int, failed: int, recipients: int} */
    public function handle(): array
    {
        $settings = BridgeSettings::of($this->context->getOrFail());
        $result = ['synced' => 0, 'failed' => 0, 'recipients' => 0];
        if ($settings->apiKey === null) {
            return $result;
        }
        $bridge = new BridgeCampaigns(BridgeClient::forSettings($settings));
        $campaigns = Campaign::query()->whereNotNull('bridge_campaign_id')->whereNotNull('sent_at')
            ->where(fn ($query) => $query->whereIn('status', ['scheduled', 'dispatching', 'sending', 'paused'])
                ->orWhere('sent_at', '>=', now()->subDays(self::RECENT_DAYS))
                ->orWhere(fn ($query) => $query->where('channel', 'email')
                    ->where('sent_at', '>=', now()->subDays(max(EmailTracking::WINDOWS)))
                    ->where(fn ($query) => $query->whereNull('tracking_checked_at')->orWhere('tracking_checked_at', '<=', now()->subHour()))))
            ->orderBy('id')->get()
            ->filter(fn (Campaign $campaign): bool => self::moving($campaign) || EmailTracking::measuring($campaign));

        foreach ($campaigns as $campaign) {
            try {
                $result['recipients'] += $this->sync($bridge, $campaign);
                $result['synced']++;
            } catch (BridgeError $error) {
                $result['failed']++;
                Log::warning('Bridge campaign sync failed', ['campaign_id' => $campaign->id, 'error' => $error->getMessage()]);
            }
        }

        return $result;
    }

    /** Bridge may still change its status or its deliveries. */
    public static function moving(Campaign $campaign): bool
    {
        return in_array($campaign->status, ['scheduled', 'dispatching', 'sending', 'paused'], true)
            || ($campaign->sent_at !== null && $campaign->sent_at->gte(now()->subDays(self::RECENT_DAYS)));
    }

    /** One campaign: its status, each recipient's result and, in emails, opens and clicks. Returns how many recipients changed. */
    public function sync(BridgeCampaigns $bridge, Campaign $campaign): int
    {
        $bridge->refresh($campaign);
        $changed = $bridge->syncRecipients($campaign);
        $bridge->syncTracking($campaign);

        return $changed;
    }
}
