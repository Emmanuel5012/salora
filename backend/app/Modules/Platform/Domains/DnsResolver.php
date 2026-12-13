<?php

namespace App\Modules\Platform\Domains;

/** The questions the registry asks of DNS. Answers are lower case without a trailing dot. Tests supply a fake. */
interface DnsResolver
{
    /** @return array<int, string> the TXT strings of a name (each record's chunks joined) */
    public function txt(string $name): array;

    /** @return array<int, string> the CNAME targets of a name */
    public function cname(string $host): array;

    /** @return array<int, string> the A and AAAA addresses a host resolves to */
    public function addresses(string $host): array;
}
