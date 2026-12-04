<?php

namespace App\Domain\Communications\Actions;

use App\Domain\Accounts\Models\Contact;
use App\Domain\Communications\Jobs\DeliverCommunicationMessage;
use App\Domain\Communications\Models\CommunicationJourney;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Insights\Models\AccountProductCycle;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Feature;

final class MaterializeDueJourneys
{
    public function handle(): int
    {
        if (! Feature::active('b2c')) {
            return 0;
        }
        $tenant = app(TenantContext::class)->getOrFail();
        $tenantId = (int) $tenant->getKey();
        $settings = $tenant->settings ?? [];
        $communications = $settings['communications'] ?? [];
        $testMode = (bool) ($communications['test_mode'] ?? true);
        $enabled = (bool) ($communications['enabled'] ?? false) && ! $testMode;
        $cap = max(1, min(20, (int) ($communications['weekly_frequency_cap'] ?? 3)));
        $queued = 0;
        $journeys = CommunicationJourney::query()->where('is_active', true)->with('template')->get();
        foreach ($journeys as $journey) {
            if (! $journey->template || ! $journey->template->is_active || $journey->channel !== $journey->template->channel) {
                continue;
            }
            $cycles = AccountProductCycle::query()->whereNotNull($journey->anchor)->with('product:id,name')->get();
            foreach ($cycles as $cycle) {
                $anchor = $journey->anchor === 'reminder_at' ? $cycle->reminder_at : $cycle->next_estimated_at;
                if (! $anchor) {
                    continue;
                }
                $scheduled = $anchor->copy()->addDays((int) $journey->offset_days);
                if ($scheduled > now() || $scheduled < now()->subDays(30)) {
                    continue;
                }
                $dedupeBase = implode('|', [$journey->id, $cycle->account_id, $cycle->product_id, $cycle->last_order_at?->format('YmdHis')]);
                $purchaseAfter = DB::table('orders')->join('order_items', function ($join) {
                    $join->on('order_items.tenant_id', '=', 'orders.tenant_id')->on('order_items.order_id', '=', 'orders.id');
                })
                    ->where('orders.tenant_id', $tenantId)->where('orders.account_id', $cycle->account_id)->where('orders.status', 'completed')
                    ->where('orders.occurred_at', '>', $cycle->last_order_at)->where('order_items.product_id', $cycle->product_id)->exists();
                $contacts = Contact::query()->where('account_id', $cycle->account_id)->whereHas('communicationPreferences', fn ($q) => $q->where('channel', $journey->channel)->where('consent_status', 'granted')->where('is_allowed', true)->whereNotNull('consented_at')->whereNotNull('consent_source')->whereNotNull('legal_basis'))->get();
                if ($purchaseAfter || $contacts->isEmpty()) {
                    CommunicationMessage::query()->where('journey_id', $journey->id)->where('account_id', $cycle->account_id)->where('product_id', $cycle->product_id)->where('anchor_order_at', $cycle->last_order_at)->whereIn('status', ['scheduled', 'simulated'])->update(['status' => 'suppressed', 'suppression_reason' => $purchaseAfter ? 'purchase_after_anchor' : 'no_consented_contact']);
                    $this->logSuppression($tenantId, $cycle, $journey, $scheduled, $dedupeBase.($purchaseAfter ? '|purchase' : '|no-consent'), $purchaseAfter ? 'purchase_after_anchor' : 'no_consented_contact');

                    continue;
                }
                foreach ($contacts as $contact) {
                    $dedupe = 'journey:'.hash('sha256', $dedupeBase.'|contact:'.$contact->id);
                    $existing = CommunicationMessage::query()->where('dedupe_key', $dedupe)->first();
                    $recentQuery = CommunicationMessage::query()->where('contact_id', $contact->id)->where('channel', $journey->channel)->whereIn('status', ['queued', 'sent', 'delivered', 'replied'])->where('created_at', '>=', now()->subDays(7));
                    if ($existing) {
                        $recentQuery->where('id', '!=', $existing->id);
                    }$recent = $recentQuery->count();
                    if ($recent >= $cap) {
                        if ($existing && in_array($existing->status, ['scheduled', 'simulated', 'queued'], true)) {
                            $existing->update(['status' => 'suppressed', 'suppression_reason' => 'frequency_cap']);
                        } else {
                            $this->logSuppression($tenantId, $cycle, $journey, $scheduled, $dedupe, 'frequency_cap', $contact->id);
                        }

continue;
                    }
                    if ($existing) {
                        if ($enabled && in_array($existing->status, ['scheduled', 'simulated', 'queued'], true)) {
                            if ($existing->status !== 'queued') {
                                $existing->update(['status' => 'queued']);
                            }DeliverCommunicationMessage::dispatch($tenantId, $existing->id, $contact->id, $journey->channel);
                            $queued++;
                        } elseif ($testMode && in_array($existing->status, ['scheduled', 'queued'], true)) {
                            $existing->update(['status' => 'simulated']);
                        }

continue;
                    }
                    $status = $testMode ? 'simulated' : ($enabled ? 'queued' : 'scheduled');
                    $message = CommunicationMessage::query()->firstOrCreate(['dedupe_key' => $dedupe], ['account_id' => $cycle->account_id, 'contact_id' => $contact->id, 'journey_id' => $journey->id, 'template_id' => $journey->template_id, 'product_id' => $cycle->product_id, 'channel' => $journey->channel, 'status' => $status, 'anchor_order_at' => $cycle->last_order_at, 'scheduled_at' => $scheduled, 'metadata' => ['offset_days' => (int) $journey->offset_days, 'next_purchase_at' => $cycle->next_estimated_at?->format('Y-m-d')]]);
                    if ($enabled && ($message->wasRecentlyCreated || in_array($message->status, ['scheduled', 'simulated'], true))) {
                        $message->update(['status' => 'queued']);
                        DeliverCommunicationMessage::dispatch($tenantId, $message->id, $contact->id, $journey->channel);
                        $queued++;
                    }
                }
            }
        }

        return $queued;
    }

    private function logSuppression(int $tenantId, AccountProductCycle $cycle, CommunicationJourney $journey, $scheduled, string $key, string $reason, ?int $contactId = null): void
    {
        $dedupe = 'journey:'.hash('sha256', $key);
        CommunicationMessage::query()->firstOrCreate(['dedupe_key' => $dedupe], ['account_id' => $cycle->account_id, 'contact_id' => $contactId, 'journey_id' => $journey->id, 'template_id' => $journey->template_id, 'product_id' => $cycle->product_id, 'channel' => $journey->channel, 'status' => 'suppressed', 'suppression_reason' => $reason, 'dedupe_key' => $dedupe, 'anchor_order_at' => $cycle->last_order_at, 'scheduled_at' => $scheduled, 'metadata' => []]);
    }
}
