<?php

namespace App\Domain\Forms\Support;

use App\Domain\Accounts\Models\Account;
use App\Domain\Forms\Models\DataForm;

/**
 * The short check the customer passes before seeing or changing anything: the last
 * four digits of their document (default) or of their phone. When the account lacks
 * that data the other one is asked; with neither, the link alone is enough (it is
 * personal and random, like a password reset link).
 */
final class FormVerification
{
    public const HINTS = [
        'document_last4' => 'Escribe los últimos 4 dígitos de tu documento de identidad.',
        'phone_last4' => 'Escribe los últimos 4 dígitos de tu número de teléfono.',
    ];

    /** @return array{mode: string, code: string}|null what the customer must type, or null when nothing is asked */
    public static function expected(DataForm $form, Account $account): ?array
    {
        if ($form->verification === 'none') {
            return null;
        }
        $values = [
            'document_last4' => self::lastDigits($account->document_number),
            'phone_last4' => self::lastDigits($account->phone),
        ];
        $order = $form->verification === 'phone_last4' ? ['phone_last4', 'document_last4'] : ['document_last4', 'phone_last4'];
        foreach ($order as $mode) {
            if ($values[$mode] !== null) {
                return ['mode' => $mode, 'code' => $values[$mode]];
            }
        }

        return null;
    }

    public static function matches(string $expected, string $given): bool
    {
        $digits = preg_replace('/\D/', '', $given) ?? '';

        return strlen($digits) === 4 && hash_equals($expected, $digits);
    }

    private static function lastDigits(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value) ?? '';

        return strlen($digits) >= 4 ? substr($digits, -4) : null;
    }
}
