<?php

namespace App\Modules\Platform\Domains;

use Carbon\CarbonImmutable;

/** What a TLS check of a hostname found. status: valid | expiring | expired | mismatch | untrusted | unreachable. */
final class CertificateReport
{
    /** @param array<int, string> $names */
    public function __construct(
        public readonly string $status,
        public readonly ?string $issuer = null,
        public readonly ?CarbonImmutable $expiresAt = null,
        public readonly array $names = [],
        public readonly ?string $message = null,
    ) {}

    /** A certificate good enough to serve traffic: trusted, for this name, and not expired. */
    public function isServing(): bool
    {
        return in_array($this->status, ['valid', 'expiring'], true);
    }
}
