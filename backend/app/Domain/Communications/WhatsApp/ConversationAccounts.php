<?php

namespace App\Domain\Communications\WhatsApp;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use App\Domain\Communications\Audience\Addresses;

/** Finds the CRM account behind each conversation by its phone number (the account's or a contact's). */
final class ConversationAccounts
{
    /**
     * @param  list<array<string, mixed>>  $conversations
     * @return list<array<string, mixed>> the same conversations with `account` ({id, name} or null)
     */
    public static function attach(array $conversations): array
    {
        $phones = [];
        foreach ($conversations as $conversation) {
            if (($phone = Addresses::phone($conversation['contact_phone'])) !== null) {
                $phones[$phone] = substr($phone, -10);
            }
        }
        $found = $phones === [] ? [] : self::find(array_values(array_unique($phones)));

        return array_map(fn (array $conversation): array => [
            ...$conversation,
            'account' => $found[Addresses::phone($conversation['contact_phone']) ?? ''] ?? null,
        ], $conversations);
    }

    /**
     * @param  list<string>  $endings  last 10 digits, however the number was typed in the CRM
     * @return array<string, array{id: int, name: string}> by international number
     */
    private static function find(array $endings): array
    {
        $marks = implode(',', array_fill(0, count($endings), '?'));
        $filter = "right(regexp_replace(phone, '\\D', '', 'g'), 10) in ({$marks})";
        $found = [];
        foreach (Account::query()->whereNotNull('phone')->whereRaw($filter, $endings)->orderBy('id')->get(['id', 'name', 'phone']) as $account) {
            $found[Addresses::phone($account->phone) ?? ''] ??= ['id' => $account->id, 'name' => $account->name];
        }
        foreach (Contact::query()->with('account:id,name')->whereNotNull('phone')->whereRaw($filter, $endings)->orderBy('id')->get() as $contact) {
            if ($contact->account !== null) {
                $found[Addresses::phone($contact->phone) ?? ''] ??= ['id' => $contact->account->id, 'name' => $contact->account->name];
            }
        }
        unset($found['']);

        return $found;
    }
}
