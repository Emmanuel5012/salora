<?php

namespace App\Modules\Platform\Domains;

interface CertificateChecker
{
    public function check(string $hostname): CertificateReport;
}
