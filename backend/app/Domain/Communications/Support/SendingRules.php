<?php

namespace App\Domain\Communications\Support;

use App\Domain\Accounts\Models\Contact;
use App\Domain\Accounts\Models\ContactCommunicationPreference;
use App\Domain\Communications\Models\CommunicationMessage;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The checks every message passes, both when it is scheduled and right before
 * it is delivered: consent (Ley 1581 de 2012), a newer purchase of the same
 * product and the weekly frequency cap per contact and channel.
 */
final class SendingRules
{
    /** Statuses that count against the frequency cap. */
    public const COUNTED = ['queued', 'sent', 'delivered', 'replied'];

    /**
     * Contacts with a valid, documented consent for the channel.
     *
     * @param  Builder<Contact>  $contacts
     * @return Builder<Contact>
     */
    public function withConsent(Builder $contacts, string $channel): Builder
    {
        return $contacts->whereHas('communicationPreferences', fn (Builder $preference) => $this->consented($preference, $channel));
    }

    public function hasConsent(int $contactId, string $channel): bool
    {
        return $this->consented(ContactCommunicationPreference::query()->where('contact_id', $contactId), $channel)->exists();
    }

    public function purchasedSince(int $accountId, int $productId, ?DateTimeInterface $since): bool
    {
        if ($since === null) {
            return false;
        }

        return DB::table('orders')
            ->join('order_items', fn ($join) => $join->on('order_items.tenant_id', '=', 'orders.tenant_id')->on('order_items.order_id', '=', 'orders.id'))
            ->where('orders.account_id', $accountId)
            ->where('orders.status', 'completed')
            ->where('orders.occurred_at', '>', $since)
            ->where('order_items.product_id', $productId)
            ->exists();
    }

    /**
     * Messages already sent or on their way to this contact and channel in the last 7 days.
     *
     * @param  list<string>  $statuses
     */
    public function recentCount(int $contactId, string $channel, ?int $except = null, array $statuses = self::COUNTED): int
    {
        return CommunicationMessage::query()
            ->where('contact_id', $contactId)
            ->where('channel', $channel)
            ->whereIn('status', $statuses)
            ->where('created_at', '>=', now()->subDays(7))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->count();
    }

    /**
     * The same consent conditions as raw SQL over a preference aliased `p`,
     * for bulk queries (campaign audiences).
     *
     * @return literal-string
     */
    public static function consentSql(): string
    {
        return "p.consent_status = 'granted' AND p.is_allowed = true AND p.consented_at IS NOT NULL"
            .' AND p.consent_source IS NOT NULL AND p.legal_basis IS NOT NULL';
    }

    /**
     * @template TBuilder of Builder<ContactCommunicationPreference>
     *
     * @param  TBuilder  $preference
     * @return TBuilder
     */
    private function consented(Builder $preference, string $channel): Builder
    {
        return $preference->where('channel', $channel)
            ->where('consent_status', 'granted')
            ->where('is_allowed', true)
            ->whereNotNull('consented_at')
            ->whereNotNull('consent_source')
            ->whereNotNull('legal_basis');
    }
}
