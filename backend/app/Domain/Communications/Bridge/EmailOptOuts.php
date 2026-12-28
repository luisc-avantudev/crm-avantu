<?php

namespace App\Domain\Communications\Bridge;

use App\Domain\Accounts\Models\AccountActivity;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Communications\Audience\Addresses;
use App\Domain\Communications\Models\Campaign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Keeps email opt-outs the same on both sides. Who unsubscribes from an email loses
 * the consent in the CRM, and who withdraws it in the CRM is registered in Bridge
 * (POST /email-marketing-exclusions), which then leaves the address out of every
 * marketing email of the company.
 *
 * Bridge lists its exclusions without the address, so the CRM learns them from the
 * results of each campaign and from the webhook. Nor does it have a way to undo one.
 */
final class EmailOptOuts
{
    public const UNSUBSCRIBED = 'Baja desde un correo';

    public const SPAM = 'Marcó un correo como spam';

    /** Registered per run: the rest goes in the next one, five minutes later. */
    private const BATCH = 200;

    /** After this many failures in a row (a missing permission, Bridge down) the run stops. */
    private const MAX_FAILURES = 3;

    /**
     * Withdraws the email consent of everybody with this address, and of the contact
     * the email was sent to. Returns how many contacts changed.
     */
    public static function withdraw(?string $address, ?int $contactId, string $reason, ?Carbon $at = null): int
    {
        $email = Addresses::email($address);
        if ($email === null && $contactId === null) {
            return 0;
        }
        $contacts = Contact::query()->where(fn (Builder $query) => $query
            ->when($email !== null, fn (Builder $query) => $query->orWhereRaw('lower(trim(email)) = ?', [$email]))
            ->when($contactId !== null, fn (Builder $query) => $query->orWhere('id', $contactId)))->get();
        $changed = 0;
        foreach ($contacts as $contact) {
            $preference = ContactCommunicationPreference::query()->firstOrNew(['contact_id' => $contact->id, 'channel' => 'email']);
            if ($preference->exists && $preference->consent_status === 'withdrawn') {
                continue;
            }
            $preference->fill([
                'account_id' => $contact->account_id, 'is_allowed' => false, 'consent_status' => 'withdrawn',
                'consented_at' => $at ?? now(), 'consent_source' => $reason,
            ])->save();
            AccountActivity::query()->create([
                'account_id' => $contact->account_id, 'channel' => 'email', 'type' => 'note',
                'title' => 'Ya no recibe correos',
                'description' => $reason.'. Se retiró el consentimiento de correo de '.trim($contact->first_name.' '.$contact->last_name).'.',
                'occurred_at' => $at ?? now(),
            ]);
            $changed++;
        }

        return $changed;
    }

    /**
     * Registers in Bridge the withdrawals it does not have yet. The ones it refuses
     * stay pending and are tried again in the next run.
     *
     * @return array{registered: int, failed: int}
     */
    public static function register(BridgeSettings $settings): array
    {
        $result = ['registered' => 0, 'failed' => 0];
        if (! $settings->configured()) {
            return $result;
        }
        $client = BridgeClient::forSettings($settings);
        $failures = 0;
        // In random order, so addresses Bridge refuses never hold back the others.
        foreach (self::pendingQuery($settings)->inRandomOrder()->limit(self::BATCH)->with('contact')->get() as $preference) {
            $email = Addresses::email($preference->contact?->email);
            try {
                // An impossible address receives nothing: there is nothing to register.
                if ($email !== null) {
                    $client->post('/email-marketing-exclusions', ['email' => $email]);
                }
                ContactCommunicationPreference::query()->whereKey($preference->id)->toBase()
                    ->update(['bridge_opt_out' => md5(mb_strtolower(trim((string) $preference->contact?->email)).self::key($settings))]);
                $result['registered']++;
                $failures = 0;
            } catch (BridgeError $error) {
                $result['failed']++;
                Log::warning('Bridge opt-out failed', ['contact_id' => $preference->contact_id, 'error' => $error->getMessage()]);
                if (++$failures >= self::MAX_FAILURES) {
                    break;
                }
            }
        }

        return $result;
    }

    /** Withdrawals Bridge does not have yet. */
    public static function pending(BridgeSettings $settings): int
    {
        return $settings->configured() ? self::pendingQuery($settings)->count() : 0;
    }

    /** People in the campaign's list who withdrew their consent after it was built. */
    public static function withdrawnSince(Campaign $campaign): int
    {
        return $campaign->recipients()->where('is_holdout', false)->whereExists(fn ($query) => $query->selectRaw('1')
            ->from('contact_communication_preferences as p')
            ->whereColumn('p.tenant_id', 'campaign_recipients.tenant_id')->whereColumn('p.contact_id', 'campaign_recipients.contact_id')
            ->where('p.channel', $campaign->channel)->where('p.consent_status', 'withdrawn'))->count();
    }

    /** @return Builder<ContactCommunicationPreference> */
    private static function pendingQuery(BridgeSettings $settings): Builder
    {
        // A new address or another Bridge key changes the fingerprint: it is registered again.
        return ContactCommunicationPreference::query()->where('channel', 'email')->where('consent_status', 'withdrawn')
            ->whereHas('contact', fn (Builder $contact) => $contact->whereRaw("trim(coalesce(email, '')) <> ''")
                ->whereRaw('contact_communication_preferences.bridge_opt_out IS DISTINCT FROM md5(lower(trim(email)) || ?)', [self::key($settings)]));
    }

    private static function key(BridgeSettings $settings): string
    {
        return '|'.substr(hash('sha256', (string) $settings->apiKey), 0, 16);
    }
}
