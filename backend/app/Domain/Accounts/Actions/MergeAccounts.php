<?php

namespace App\Domain\Accounts\Actions;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Accounts\Models\CustomRecord;
use App\Domain\Communications\Models\CampaignRecipient;
use App\Domain\Communications\Models\CommunicationMessage;
use App\Domain\Forms\Models\DataFormLink;
use App\Domain\Insights\Jobs\RecalculateAccountInsightsJob;
use App\Domain\Integrations\Models\StockReservation;
use App\Domain\Loyalty\Models\LoyaltyMovement;
use App\Domain\Sales\Models\Lead;
use App\Domain\Sales\Models\Opportunity;
use App\Domain\Sales\Models\Quote;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

final class MergeAccounts
{
    public function handle(Account $survivor, Account $duplicate): Account
    {
        if ($survivor->is($duplicate)) {
            throw ValidationException::withMessages(['duplicate_account_id' => 'Selecciona otra cuenta para fusionar.']);
        }
        if ($survivor->type !== $duplicate->type) {
            throw ValidationException::withMessages(['duplicate_account_id' => 'Solo se pueden fusionar cuentas del mismo tipo.']);
        }

        $merged = DB::transaction(function () use ($survivor, $duplicate): Account {
            if (! $survivor->email && $duplicate->email) {
                $survivor->email = $duplicate->email;
            }
            if (! $survivor->phone && $duplicate->phone) {
                $survivor->phone = $duplicate->phone;
            }
            if (! $survivor->document_number && $duplicate->document_number) {
                $survivor->document_type = $duplicate->document_type;
                $survivor->document_number = $duplicate->document_number;
            }
            $survivor->custom_fields = array_merge($duplicate->custom_fields ?? [], $survivor->custom_fields ?? []);
            $survivor->save();

            $duplicate->contacts()->update(['account_id' => $survivor->id]);
            $duplicate->activities()->update(['account_id' => $survivor->id]);
            $duplicate->orders()->update(['account_id' => $survivor->id]);
            CustomRecord::query()->where('account_id', $duplicate->id)->update(['account_id' => $survivor->id]);
            ContactCommunicationPreference::query()->where('account_id', $duplicate->id)->update(['account_id' => $survivor->id]);
            // Message history moves too, so deduplication and frequency caps keep working after the merge.
            CommunicationMessage::query()->where('account_id', $duplicate->id)->update(['account_id' => $survivor->id]);
            // The survivor keeps the points of both.
            LoyaltyMovement::query()->where('account_id', $duplicate->id)->update(['account_id' => $survivor->id]);
            // Everything else that hangs from an account: deleting the duplicate would delete it too.
            foreach ([CampaignRecipient::class, DataFormLink::class, StockReservation::class, Lead::class, Opportunity::class, Quote::class] as $model) {
                $model::query()->where('account_id', $duplicate->id)->update(['account_id' => $survivor->id]);
            }
            DB::table('repurchase_links')->where('tenant_id', $survivor->tenant_id)->where('account_id', $duplicate->id)->update(['account_id' => $survivor->id]);
            $duplicate->delete();

            return $survivor->refresh();
        });

        // Cycles, scores and segment memberships of the duplicate were dropped with it: rebuild them on the survivor.
        if (Feature::active('b2c')) {
            RecalculateAccountInsightsJob::dispatch((int) app(TenantContext::class)->id(), [$merged->id]);
        }

        return $merged;
    }
}
