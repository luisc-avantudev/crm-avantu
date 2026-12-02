<?php

namespace App\Domain\Tenancy\Http\Requests;

/**
 * Validation for a tenant's regional settings.
 */
final class RegionalRules
{
    /**
     * @return array<string, list<string>>
     */
    public static function rules(bool $required): array
    {
        $presence = $required ? 'required' : 'sometimes';

        return [
            'currency' => [$presence, 'string', 'regex:/^[A-Z]{3}$/'],
            'timezone' => [$presence, 'string', 'timezone:all'],
            'locale' => [$presence, 'string', 'regex:/^[a-z]{2,3}(-[A-Z]{2})?$/'],
        ];
    }
}
