<?php

namespace App\Domain\Tenancy\CustomDomains;

/**
 * DnsLookup through the server's resolver.
 */
class SystemDnsLookup implements DnsLookup
{
    public function txt(string $name): array
    {
        $values = [];
        foreach ($this->records($name, DNS_TXT) as $record) {
            // Long TXT values come split in parts: join them.
            $entries = $record['entries'] ?? null;
            $values[] = is_array($entries) ? implode('', array_map(strval(...), $entries)) : (string) ($record['txt'] ?? '');
        }

        return $values;
    }

    public function cname(string $name): ?string
    {
        foreach ($this->records($name, DNS_CNAME) as $record) {
            if (isset($record['target'])) {
                return rtrim(strtolower((string) $record['target']), '.');
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function records(string $name, int $type): array
    {
        $records = @dns_get_record($name, $type);

        return is_array($records) ? $records : [];
    }
}
