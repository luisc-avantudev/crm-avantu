<?php

namespace App\Domain\Admin\Http\Requests;

use App\Domain\Tenancy\Models\Tenant;

/**
 * The company's allowed email domains, as the platform administrator types
 * them: "laholandapets.com" or "@laholandapets.com". An empty list (or null)
 * means any domain.
 */
final class EmailDomainRules
{
    public const PATTERN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'allowed_email_domains' => ['sometimes', 'nullable', 'array', 'max:20'],
            'allowed_email_domains.*' => ['string', 'max:253', 'regex:'.self::PATTERN],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        if (array_key_exists('allowed_email_domains', $input) && (is_array($input['allowed_email_domains']) || $input['allowed_email_domains'] === null)) {
            $input['allowed_email_domains'] = Tenant::normalizeEmailDomains($input['allowed_email_domains']);
        }

        return $input;
    }
}
