<?php

namespace App\Domain\Accounts\Support;

/**
 * DIAN check digit ("dígito de verificación") of a Colombian NIT or cédula.
 * eSuite shows it on screen but does not return it, so the CRM works it out
 * from the document number. Null when the document is not a plain number.
 */
final class VerificationDigit
{
    private const WEIGHTS = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71];

    public static function of(?string $document): ?string
    {
        $digits = preg_replace('/[^0-9A-Za-z]/', '', (string) $document) ?? '';
        if ($digits === '' || ! ctype_digit($digits) || strlen($digits) > count(self::WEIGHTS)) {
            return null;
        }
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $position => $digit) {
            $sum += (int) $digit * self::WEIGHTS[$position];
        }
        $rest = $sum % 11;

        return (string) ($rest > 1 ? 11 - $rest : $rest);
    }
}
