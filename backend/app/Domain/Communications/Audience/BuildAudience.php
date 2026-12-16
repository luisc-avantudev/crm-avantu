<?php

namespace App\Domain\Communications\Audience;

use App\Domain\Communications\Support\CommunicationSettings;
use App\Domain\Communications\Support\SendingRules;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves who a campaign goes to. For each account that matches the filters it
 * picks one contact with documented consent for the channel (primary contact
 * first) and a valid address, the contact's own or else the account's. Accounts
 * over the weekly cap or with an address already used are left out, and a stable
 * share goes to the control group (holdout) when one is asked for.
 */
final class BuildAudience
{
    private const CHUNK = 1000;

    public function __construct(
        private readonly TenantContext $context,
        private readonly AudienceQuery $query,
    ) {}

    public function handle(AudienceFilters $filters): AudienceResult
    {
        $channel = $filters->channel;
        $cap = CommunicationSettings::of($this->context->getOrFail())->weeklyCap;
        $excluded = array_fill_keys(array_keys(AudienceResult::REASONS), 0);
        $recipients = [];
        $holdout = [];
        $seen = [];
        $matched = 0;

        $this->query->accounts($filters)
            ->reorder()->orderBy('accounts.id')
            ->select(['accounts.id', 'accounts.name', 'accounts.email', 'accounts.phone'])
            ->toBase()
            ->chunk(self::CHUNK, function ($accounts) use ($channel, $cap, $filters, &$excluded, &$recipients, &$holdout, &$seen, &$matched): void {
                $matched += $accounts->count();
                $ids = array_values(array_map(fn (mixed $id): int => (int) $id, $accounts->pluck('id')->all()));
                $contacts = $this->contacts($ids, $channel);
                $recent = $this->recentCounts(array_values(array_map(fn (mixed $id): int => (int) $id, $contacts->pluck('id')->all())), $channel);
                $byAccount = $contacts->groupBy('account_id');

                foreach ($accounts as $account) {
                    $accountId = (int) $account->id;
                    $own = $byAccount->get($accountId, collect());
                    if ($own->isEmpty()) {
                        $excluded['no_contact']++;

                        continue;
                    }
                    $consented = $own->filter(fn (\stdClass $contact): bool => (bool) $contact->consented);
                    if ($consented->isEmpty()) {
                        $excluded['no_consent']++;

                        continue;
                    }
                    $chosen = null;
                    $address = null;
                    $hadRaw = false;
                    $accountRaw = $channel === 'email' ? $account->email : $account->phone;
                    foreach ($consented as $contact) {
                        $raw = $channel === 'email' ? $contact->email : $contact->phone;
                        $raw = trim((string) $raw) !== '' ? $raw : $accountRaw;
                        $hadRaw = $hadRaw || trim((string) $raw) !== '';
                        $address = Addresses::for($channel, $raw);
                        if ($address !== null) {
                            $chosen = $contact;
                            break;
                        }
                    }
                    if ($chosen === null || $address === null) {
                        $excluded[$hadRaw ? 'invalid_address' : 'no_address']++;

                        continue;
                    }
                    if (($recent[(int) $chosen->id] ?? 0) >= $cap) {
                        $excluded['weekly_cap']++;

                        continue;
                    }
                    if (isset($seen[$address])) {
                        $excluded['duplicate']++;

                        continue;
                    }
                    $seen[$address] = true;
                    $row = [
                        'account_id' => $accountId,
                        'account_name' => (string) $account->name,
                        'contact_id' => (int) $chosen->id,
                        'contact_name' => trim($chosen->first_name.' '.($chosen->last_name ?? '')),
                        'address' => $address,
                    ];
                    if ($this->inHoldout($accountId, $filters)) {
                        $holdout[] = $row;
                    } else {
                        $recipients[] = $row;
                    }
                }
            });

        return new AudienceResult($channel, $matched, $recipients, $holdout, $excluded);
    }

    /** Same account, same seed: same group, so a preview and the real send agree. */
    private function inHoldout(int $accountId, AudienceFilters $filters): bool
    {
        return $filters->holdoutPercent > 0 && crc32($filters->holdoutSeed.':'.$accountId) % 100 < $filters->holdoutPercent;
    }

    /**
     * Contacts of the accounts, primary first, with whether they consented to the channel.
     *
     * @param  list<int>  $accountIds
     * @return Collection<int, \stdClass>
     */
    private function contacts(array $accountIds, string $channel): Collection
    {
        if ($accountIds === []) {
            return collect();
        }
        $consent = SendingRules::consentSql();

        return DB::table('contacts')
            ->whereIn('contacts.account_id', $accountIds)
            ->select(['contacts.id', 'contacts.account_id', 'contacts.first_name', 'contacts.last_name', 'contacts.email', 'contacts.phone'])
            ->selectRaw("EXISTS (SELECT 1 FROM contact_communication_preferences p WHERE p.tenant_id = contacts.tenant_id AND p.contact_id = contacts.id AND p.channel = ? AND {$consent}) AS consented", [$channel])
            ->orderByDesc('contacts.is_primary')
            ->orderBy('contacts.id')
            ->get();
    }

    /**
     * Messages counted against the weekly cap, by contact.
     *
     * @param  list<int>  $contactIds
     * @return array<int, int>
     */
    private function recentCounts(array $contactIds, string $channel): array
    {
        if ($contactIds === []) {
            return [];
        }

        return DB::table('communication_messages')
            ->whereIn('contact_id', $contactIds)
            ->where('channel', $channel)
            ->whereIn('status', SendingRules::COUNTED)
            ->where('created_at', '>=', now()->subDays(7))
            ->groupBy('contact_id')
            ->selectRaw('contact_id, count(*) AS total')
            ->pluck('total', 'contact_id')
            ->mapWithKeys(fn (mixed $total, mixed $id): array => [(int) $id => (int) $total])
            ->all();
    }
}
