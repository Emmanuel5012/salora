<?php

namespace Tests\Support;

use App\Modules\Platform\Domains\CertificateChecker;
use App\Modules\Platform\Domains\CertificateReport;
use Carbon\CarbonImmutable;

/** What a TLS check of a hostname finds, as a test decides. A host nobody described is unreachable. */
class FakeCertificateChecker implements CertificateChecker
{
    /** @var array<string, CertificateReport> */
    private array $reports = [];

    public int $checks = 0;

    public function serving(string $host, int $daysLeft = 80): static
    {
        $this->reports[$host] = new CertificateReport($daysLeft <= 30 ? 'expiring' : 'valid', "Let's Encrypt", CarbonImmutable::now()->addDays($daysLeft), [$host]);

        return $this;
    }

    public function status(string $host, string $status, string $message = ''): static
    {
        $this->reports[$host] = new CertificateReport($status, 'Test CA', $status === 'expired' ? CarbonImmutable::now()->subDay() : CarbonImmutable::now()->addDays(80), [$host], $message ?: null);

        return $this;
    }

    public function check(string $hostname): CertificateReport
    {
        $this->checks++;

        return $this->reports[$hostname] ?? new CertificateReport('unreachable', message: 'No TLS connection could be made to this hostname.');
    }
}
