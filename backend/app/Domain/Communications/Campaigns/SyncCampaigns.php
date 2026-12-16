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
 * days after sending (late delivery and read receipts).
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
            ->where(fn ($query) => $query->whereIn('status', ['dispatching', 'sending', 'paused'])
                ->orWhere('sent_at', '>=', now()->subDays(self::RECENT_DAYS)))
            ->orderBy('id')->get();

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

    /** One campaign: its status, then each recipient's result. Returns how many recipients changed. */
    public function sync(BridgeCampaigns $bridge, Campaign $campaign): int
    {
        $bridge->refresh($campaign);

        return $bridge->syncRecipients($campaign);
    }
}
