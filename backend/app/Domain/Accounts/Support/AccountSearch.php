<?php

namespace App\Domain\Accounts\Support;

use App\Domain\Accounts\Models\Account;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds accounts by name or document number, whole or partial. Every word must
 * appear in the name (any order, accents and case ignored) or in the document
 * (dots, spaces and dashes ignored). An exact document comes first.
 */
final class AccountSearch
{
    private const ACCENTED = 'ÁÀÄÂÃÉÈËÊÍÌÏÎÓÒÖÔÕÚÙÜÛÑÇáàäâãéèëêíìïîóòöôõúùüûñç';

    private const PLAIN = 'AAAAAEEEEIIIIOOOOOUUUUNCaaaaaeeeeiiiiooooouuuunc';

    private const DOCUMENT = "regexp_replace(upper(accounts.document_number), '[^A-Z0-9]', '', 'g')";

    /** @param Builder<Account> $query */
    public static function apply(Builder $query, string $search): void
    {
        $words = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return;
        }
        $document = self::document($search);
        // "900.123.456-8": a NIT typed with its check digit, which is stored apart.
        $withoutDigit = preg_match('/^([\d.\s]+)-\s*(\d)$/', trim($search), $match) === 1 ? self::document($match[1]) : '';

        $query->where(function (Builder $query) use ($words, $document, $withoutDigit, $match): void {
            $query->where(function (Builder $query) use ($words): void {
                foreach ($words as $word) {
                    $query->where(function (Builder $query) use ($word): void {
                        $query->whereRaw(
                            'lower(translate(accounts.name, ?, ?)) LIKE ?',
                            [self::ACCENTED, self::PLAIN, '%'.addcslashes(self::plain($word), '%_\\').'%'],
                        );
                        self::orDocumentContains($query, self::document($word));
                    });
                }
            });
            // The whole text, for documents typed with spaces ("52 123 456").
            self::orDocumentContains($query, $document);
            if ($withoutDigit !== '') {
                $query->orWhere(fn (Builder $query) => $query
                    ->whereRaw(self::DOCUMENT.' = ?', [$withoutDigit])
                    ->where('accounts.verification_digit', $match[2]));
            }
        });
        if ($document !== '') {
            $query->orderByRaw('CASE WHEN '.self::DOCUMENT.' = ? THEN 0 ELSE 1 END', [$document]);
        }
    }

    /**
     * Only texts with a digit can be a document: a name never searches there.
     *
     * @param  Builder<Account>  $query
     */
    private static function orDocumentContains(Builder $query, string $document): void
    {
        if (preg_match('/\d/', $document) === 1) {
            $query->orWhereRaw(self::DOCUMENT.' LIKE ?', ["%{$document}%"]);
        }
    }

    private static function document(string $text): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($text)) ?? '';
    }

    private static function plain(string $text): string
    {
        return mb_strtolower(strtr($text, array_combine(mb_str_split(self::ACCENTED), mb_str_split(self::PLAIN))));
    }
}
