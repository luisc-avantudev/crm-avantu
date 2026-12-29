<?php

namespace App\Domain\Accounts\Actions;

use App\Domain\Accounts\Models\Account;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accounts of the current tenant that share a document number, compared
 * without dots, dashes or spaces (accounts.document_key).
 */
final class DuplicateAccounts
{
    /** DIAN's "consumidor final": many sales share it and it names nobody. */
    public const ANONYMOUS_DOCUMENTS = ['222222222222'];

    public function __construct(private readonly TenantContext $context) {}

    /** Same rule as the generated column accounts.document_key. */
    public static function key(?string $document): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $document)) ?? '';
    }

    /** @return Collection<int, Account> */
    public function of(?string $document, ?int $exceptId = null): Collection
    {
        $key = self::key($document);
        if ($key === '' || in_array($key, self::ANONYMOUS_DOCUMENTS, true)) {
            return new Collection;
        }

        return $this->ranked()->where('document_key', $key)->when($exceptId, fn ($query, int $id) => $query->whereKeyNot($id))->get();
    }

    /**
     * Documents held by more than one account, the most repeated first.
     *
     * @return LengthAwarePaginator<int, array{document_number: string, accounts: Collection<int, Account>}>
     */
    public function groups(int $perPage): LengthAwarePaginator
    {
        $page = Account::query()
            ->select('document_key')
            ->whereNotNull('document_key')
            ->whereNotIn('document_key', self::ANONYMOUS_DOCUMENTS)
            ->groupBy('document_key')
            ->havingRaw('count(*) > 1')
            ->orderByRaw('count(*) DESC, document_key')
            ->paginate($perPage);
        $accounts = $this->ranked()->whereIn('document_key', $page->pluck('document_key'))->get()->groupBy('document_key');

        return $page->through(fn (Account $row) => [
            'document_number' => (string) $row->document_key,
            'accounts' => $accounts->get($row->document_key) ?? new Collection,
        ]);
    }

    /**
     * Holds the document until the transaction ends, so two people (or a person and the
     * eSuite sync, which takes the same lock) cannot create the same customer at once.
     */
    public function lock(?string $document): void
    {
        $key = self::key($document);
        if ($key !== '') {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$this->context->id().':account:'.$key]);
        }
    }

    /** Fails when another account already has the document. Call it inside the transaction that saves. */
    public function assertNone(?string $document, ?int $exceptId = null): void
    {
        $this->lock($document);
        $existing = $this->of($document, $exceptId)->first();
        if ($existing !== null) {
            throw ValidationException::withMessages(['document_number' => "La cuenta «{$existing->name}» ya tiene el documento {$existing->document_number}."]);
        }
    }

    /**
     * The first one is the best to keep: the one with most purchases, then the oldest.
     *
     * @return Builder<Account>
     */
    private function ranked(): Builder
    {
        return Account::query()->withCount('orders')->withMax('orders', 'occurred_at')->orderByDesc('orders_count')->orderBy('id');
    }
}
