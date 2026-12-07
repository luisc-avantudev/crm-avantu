<?php

namespace App\Domain\Communications\Actions;

use App\Domain\Accounts\Models\Contact;
use App\Domain\Analytics\Support\Holdout;
use App\Domain\Communications\Jobs\DeliverCommunicationMessage;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Communications\Support\SendingRules;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Repurchase\Actions\StockGate;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Laravel\Pennant\Feature;

/**
 * Creates the messages whose journey date has arrived (within the last 30 days),
 * one per consenting contact, and queues them when sending is live.
 *
 * Idempotent: every message has a dedupe key per journey, account, product,
 * purchase that anchors the cycle and contact, so running it twice sends nothing twice.
 *
 * Accounts in the journey's control group (phase 7, Holdout) get no message: a
 * suppressed record with reason "holdout" marks the reminder they would have
 * received, so analytics can compare them with the accounts that got it.
 *
 * With the stock check on (phase 6), a reminder for a product that is out of
 * stock offers an available substitute or is postponed (StockGate).
 */
final class MaterializeDueJourneys
{
    private const LOOKBACK_DAYS = 30;

    public function __construct(private readonly TenantContext $context, private readonly SendingRules $rules, private readonly StockGate $stock) {}

    /** @return int messages queued for delivery */
    public function handle(): int
    {
        if (! Feature::active('b2c')) {
            return 0;
        }
        $settings = CommunicationSettings::of($this->context->getOrFail());
        $this->suppressOutdated();
        $queued = 0;

        $journeys = CommunicationJourney::query()->where('is_active', true)->with('template')->get();
        foreach ($journeys as $journey) {
            $template = $journey->template;
            if ($template === null || ! $template->is_active || $template->channel !== $journey->channel) {
                continue;
            }
            foreach ($this->dueCycles($journey) as $cycle) {
                $queued += $this->materialize($journey, $cycle, $settings);
            }
        }

        return $queued;
    }

    /** @return iterable<AccountProductCycle> */
    private function dueCycles(CommunicationJourney $journey): iterable
    {
        $anchor = in_array($journey->anchor, CommunicationJourney::ANCHORS, true) ? $journey->anchor : 'next_estimated_at';
        // scheduled = anchor + offset must fall in [now - lookback, now]
        $to = now()->subDays($journey->offset_days);
        $from = $to->copy()->subDays(self::LOOKBACK_DAYS);
        $segmentId = $journey->settings['segment_id'] ?? null;

        return AccountProductCycle::query()
            ->whereBetween($anchor, [$from, $to])
            ->when($segmentId !== null, fn ($query) => $query->whereExists(fn ($members) => $members->selectRaw('1')
                ->from('segment_memberships')
                ->whereColumn('segment_memberships.tenant_id', 'account_product_cycles.tenant_id')
                ->whereColumn('segment_memberships.account_id', 'account_product_cycles.account_id')
                ->where('segment_memberships.segment_id', $segmentId)
                ->whereNull('segment_memberships.exited_at')))
            ->orderBy('id')
            ->lazyById(500);
    }

    private function materialize(CommunicationJourney $journey, AccountProductCycle $cycle, CommunicationSettings $settings): int
    {
        $anchorDate = $journey->anchor === 'reminder_at' ? $cycle->reminder_at : $cycle->next_estimated_at;
        if ($anchorDate === null) {
            return 0;
        }
        $scheduled = $anchorDate->addDays($journey->offset_days);
        $base = implode('|', [$journey->id, $cycle->account_id, $cycle->product_id, $cycle->last_order_at?->format('YmdHis')]);

        $reason = match (true) {
            $this->rules->purchasedSince($cycle->account_id, $cycle->product_id, $cycle->last_order_at) => 'purchase_after_anchor',
            default => null,
        };
        $contacts = $reason === null
            ? $this->rules->withConsent(Contact::query()->where('account_id', $cycle->account_id), $journey->channel)->get()
            : collect();
        if ($reason === null && $contacts->isEmpty()) {
            $reason = 'no_consented_contact';
        }
        // Only reachable accounts are split, so both groups are comparable.
        if ($reason === null && Holdout::inControl($journey, $cycle->account_id)) {
            $reason = Holdout::REASON;
        }
        if ($reason !== null) {
            $this->suppressPending($journey, $cycle, $reason);
            $this->record($journey, $cycle, $scheduled, $base.'|'.$reason, null, 'suppressed', $reason);

            return 0;
        }

        $queued = 0;
        $stock = null;
        foreach ($contacts as $contact) {
            $message = $this->record($journey, $cycle, $scheduled, $base.'|contact:'.$contact->id, $contact->id, $settings->initialStatus());
            if (in_array($message->status, CommunicationMessage::FINAL, true) || $message->status === 'failed' || StockGate::waiting($message)) {
                continue;
            }
            if ($this->rules->recentCount($contact->id, $journey->channel, except: $message->id) >= $settings->weeklyCap) {
                $message->update(['status' => 'suppressed', 'suppression_reason' => 'frequency_cap']);

                continue;
            }
            $stock ??= $this->stock->decide($cycle->account_id, $cycle->product_id, $cycle->habitual_brand);
            if (! $this->stock->apply($message, $stock)) {
                continue;
            }
            // A message created while paused or in test mode follows the current mode.
            $status = $settings->initialStatus();
            if ($message->status !== $status && ! ($message->status === 'queued' && ! $settings->live())) {
                $message->update(['status' => $status]);
            }
            if ($settings->live()) {
                DeliverCommunicationMessage::dispatch($message->id);
                $queued++;
            }
        }

        return $queued;
    }

    private function record(CommunicationJourney $journey, AccountProductCycle $cycle, CarbonImmutable $scheduled, string $key, ?int $contactId, string $status, ?string $reason = null): CommunicationMessage
    {
        return CommunicationMessage::query()->firstOrCreate(['dedupe_key' => 'journey:'.hash('sha256', $key)], [
            'account_id' => $cycle->account_id,
            'contact_id' => $contactId,
            'journey_id' => $journey->id,
            'template_id' => $journey->template_id,
            'product_id' => $cycle->product_id,
            'channel' => $journey->channel,
            'status' => $status,
            'suppression_reason' => $reason,
            'anchor_order_at' => $cycle->last_order_at,
            'scheduled_at' => $scheduled,
            'metadata' => ['offset_days' => $journey->offset_days, 'next_purchase_at' => $cycle->next_estimated_at?->toDateString()],
        ]);
    }

    /** Pending messages whose cycle was moved forward by a newer purchase are no longer needed. */
    private function suppressOutdated(): void
    {
        CommunicationMessage::query()
            ->whereIn('status', CommunicationMessage::PENDING)
            ->whereNotNull('product_id')
            ->whereExists(fn ($cycles) => $cycles->selectRaw('1')->from('account_product_cycles')
                ->whereColumn('account_product_cycles.tenant_id', 'communication_messages.tenant_id')
                ->whereColumn('account_product_cycles.account_id', 'communication_messages.account_id')
                ->whereColumn('account_product_cycles.product_id', 'communication_messages.product_id')
                ->whereColumn('account_product_cycles.last_order_at', '>', 'communication_messages.anchor_order_at'))
            ->update(['status' => 'suppressed', 'suppression_reason' => 'purchase_after_anchor']);
    }

    /** Messages for this cycle that had not left yet are cancelled when the reason to send disappears. */
    private function suppressPending(CommunicationJourney $journey, AccountProductCycle $cycle, string $reason): void
    {
        CommunicationMessage::query()
            ->where('journey_id', $journey->id)
            ->where('account_id', $cycle->account_id)
            ->where('product_id', $cycle->product_id)
            ->where('anchor_order_at', $cycle->last_order_at)
            ->whereIn('status', CommunicationMessage::PENDING)
            ->update(['status' => 'suppressed', 'suppression_reason' => $reason]);
    }
}
