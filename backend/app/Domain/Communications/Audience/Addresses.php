<?php

namespace App\Domain\Communications\Audience;

/**
 * Normalizes the address a campaign is sent to: mobile numbers to international
 * format (+<country code><number>) and emails to lower case.
 */
final class Addresses
{
    /** Country code used when a number has none (Colombia unless configured). */
    public static function defaultCountryCode(): string
    {
        $code = preg_replace('/\D+/', '', (string) config('services.bridge.default_country_code', '57')) ?? '';

        return $code !== '' ? $code : '57';
    }

    /** International number (+573001234567) or null when it cannot be a valid number. */
    public static function phone(?string $raw, ?string $countryCode = null): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $country = $countryCode ?? self::defaultCountryCode();
        $international = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (str_starts_with($raw, '00')) {
            $digits = substr($digits, 2);
        }
        if (! $international) {
            $digits = ltrim($digits, '0');
            // A national number (e.g. 3001234567 in Colombia) gets the country code;
            // one that already starts with it and is long enough is kept as is.
            if (! (str_starts_with($digits, $country) && strlen($digits) >= 11)) {
                $digits = $country.$digits;
            }
        }
        $length = strlen($digits);
        if ($length < 10 || $length > 15) {
            return null;
        }
        // Colombian mobiles: +57 followed by 10 digits starting with 3.
        if (str_starts_with($digits, '57') && preg_match('/^573\d{9}$/', $digits) !== 1) {
            return null;
        }

        return '+'.$digits;
    }

    public static function email(?string $raw): ?string
    {
        $email = mb_strtolower(trim((string) $raw));

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    public static function for(string $channel, ?string $raw): ?string
    {
        return $channel === 'email' ? self::email($raw) : self::phone($raw);
    }
}
