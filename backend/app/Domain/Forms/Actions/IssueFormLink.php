<?php

namespace App\Domain\Forms\Actions;

use App\Domain\Forms\Models\DataForm;
use App\Domain\Forms\Models\DataFormLink;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The personal link of an account to a form. One open link per form and account is
 * reused, so a campaign, a journey and the account's page all give the customer the
 * same link; a new one is made when the last one expired, locked or was turned off.
 */
final class IssueFormLink
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(DataForm $form, int $accountId, ?int $contactId = null, string $source = 'manual', ?int $campaignId = null, ?int $messageId = null): DataFormLink
    {
        $existing = DataFormLink::query()
            ->where('form_id', $form->id)->where('account_id', $accountId)
            ->whereNull('revoked_at')->whereNull('locked_at')->where('expires_at', '>', now()->addDay())
            ->orderByDesc('id')->first();
        if ($existing !== null) {
            return $existing;
        }

        return DataFormLink::query()->create([
            'form_id' => $form->id,
            'account_id' => $accountId,
            'contact_id' => $contactId,
            'token' => Str::random(DataFormLink::TOKEN_LENGTH),
            'source' => $source,
            'campaign_id' => $campaignId,
            'message_id' => $messageId,
            'expires_at' => now()->addDays(max(1, $form->link_days)),
        ]);
    }

    /**
     * Links for many accounts at once (a campaign's audience), keyed by account id.
     *
     * @param  array<int, int|null>  $contacts  contact id per account id
     * @return array<int, string> the public address per account id
     */
    public function many(DataForm $form, array $contacts, string $source, ?int $campaignId = null): array
    {
        $accountIds = array_keys($contacts);
        $urls = [];
        foreach (array_chunk($accountIds, 1000) as $chunk) {
            $open = DataFormLink::query()
                ->where('form_id', $form->id)->whereIn('account_id', $chunk)
                ->whereNull('revoked_at')->whereNull('locked_at')->where('expires_at', '>', now()->addDay())
                ->orderBy('id')->get(['account_id', 'token']);
            foreach ($open as $link) {
                $urls[$link->account_id] = self::url($link->token);
            }
            $rows = [];
            $now = now();
            foreach ($chunk as $accountId) {
                if (isset($urls[$accountId])) {
                    continue;
                }
                $token = Str::random(DataFormLink::TOKEN_LENGTH);
                $urls[$accountId] = self::url($token);
                $rows[] = [
                    'tenant_id' => $this->context->id(), 'form_id' => $form->id, 'account_id' => $accountId, 'contact_id' => $contacts[$accountId],
                    'token' => $token, 'source' => $source, 'campaign_id' => $campaignId,
                    'expires_at' => $now->copy()->addDays(max(1, $form->link_days)), 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            if ($rows !== []) {
                DB::table('data_form_links')->insert($rows);
            }
        }

        return $urls;
    }

    /** The address the customer opens: the tenant's front, page /f/{token}. */
    public static function url(string $token): string
    {
        $slug = app(TenantContext::class)->getOrFail()->slug;
        $base = str_replace('{tenant}', $slug, (string) config('app.tenant_front_url'));

        return rtrim($base, '/').'/f/'.$token;
    }
}
