<?php

namespace App\Domain\Accounts\Actions;

use App\Domain\Accounts\Models\Account;
use App\Domain\Accounts\Models\Contact;
use Illuminate\Support\Collection;

final class ResolveAccountIdentity
{
    /** Match only one unambiguous account within the current tenant. */
    public function handle(?string $documentNumber, ?string $email, ?string $phone, ?string $documentType = null): ?Account
    {
        $matches = $this->matches($documentNumber, $email, $phone, $documentType);

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** @return Collection<int,Account> */
    public function matches(?string $documentNumber, ?string $email, ?string $phone, ?string $documentType = null): Collection
    {
        $ids = collect();
        if ($documentNumber) {
            $normalized = mb_strtoupper(preg_replace('/[^[:alnum:]]/u', '', $documentNumber) ?? '');
            if ($normalized !== '') {
                $ids = $ids->merge(Account::query()->whereRaw("regexp_replace(upper(document_number), '[^A-Z0-9]', '', 'g') = ?", [$normalized])->when($documentType, fn ($q) => $q->where(fn ($q) => $q->whereRaw('lower(document_type) = ?', [mb_strtolower((string) $documentType)])->orWhereNull('document_type')))->pluck('id'));
            }
        }
        if ($email) {
            $normalized = mb_strtolower(trim($email));
            $ids = $ids->merge(Account::query()->whereRaw('LOWER(email) = ?', [$normalized])->pluck('id'));
            $contactAccountIds = Contact::query()->whereRaw('LOWER(email) = ?', [$normalized])->pluck('account_id');
            $ids = $ids->merge($contactAccountIds);
        }
        if ($phone) {
            $normalized = preg_replace('/\D+/', '', $phone) ?? '';
            if ($normalized !== '') {
                $ids = $ids->merge(Account::query()->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') = ?", [$normalized])->pluck('id'));
                $contactIds = Contact::query()->whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') = ?", [$normalized])->pluck('account_id');
                $ids = $ids->merge($contactIds);
            }
        }
        $ids = $ids->unique()->values();

        return Account::query()->whereIn('id', $ids)->get();
    }
}
