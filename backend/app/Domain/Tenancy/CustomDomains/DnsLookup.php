<?php

namespace App\Domain\Tenancy\CustomDomains;

/**
 * Reads the DNS records that prove a company owns its domain.
 */
interface DnsLookup
{
    /**
     * The TXT values published at a name.
     *
     * @return list<string>
     */
    public function txt(string $name): array;

    /**
     * The target of the CNAME at a name, lower case and without the trailing dot, or null.
     */
    public function cname(string $name): ?string;
}
