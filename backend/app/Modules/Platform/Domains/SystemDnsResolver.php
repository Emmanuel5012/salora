<?php

namespace App\Modules\Platform\Domains;

/**
 * The operating system's resolver. Limitation: it may answer from a cache for a while after a record changes, so a record created
 * minutes ago can take a few checks to appear (the registry retries on a schedule); a second independent resolver is a later hardening step.
 */
class SystemDnsResolver implements DnsResolver
{
    public function txt(string $name): array
    {
        $out = [];
        foreach ($this->records($name, DNS_TXT) as $r) {
            $out[] = (string) ($r['txt'] ?? implode('', (array) ($r['entries'] ?? [])));
        }

        return $out;
    }

    public function cname(string $host): array
    {
        return array_map(fn ($r) => mb_strtolower(rtrim((string) ($r['target'] ?? ''), '.')), $this->records($host, DNS_CNAME));
    }

    public function addresses(string $host): array
    {
        $out = [];
        foreach ($this->records($host, DNS_A | DNS_AAAA) as $r) {
            $out[] = (string) ($r['ip'] ?? $r['ipv6'] ?? '');
        }

        return array_values(array_filter($out));
    }

    private function records(string $name, int $type): array
    {
        $records = @dns_get_record($name, $type);

        return is_array($records) ? $records : [];
    }
}
