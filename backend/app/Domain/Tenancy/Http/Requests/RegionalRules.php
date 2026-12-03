<?php

namespace App\Domain\Tenancy\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * Validation for a tenant's regional settings: currency and locale from the
 * lists in config/regional.php, time zone any IANA identifier.
 */
final class RegionalRules
{
    /**
     * @return array<string, list<string|In>>
     */
    public static function rules(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'currency' => [$presence, 'string', Rule::in(self::currencies())],
            'timezone' => [$presence, 'string', 'timezone:all'],
            'locale' => [$presence, 'string', Rule::in(self::locales())],
        ];
    }

    /**
     * @return list<string>
     */
    public static function currencies(): array
    {
        /** @var list<string> */
        return config('regional.currencies');
    }

    /**
     * @return list<string>
     */
    public static function locales(): array
    {
        /** @var list<string> */
        return config('regional.locales');
    }
}
