<?php

namespace App\Modules\Audit\Console;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Services\AuditLogger;
use Illuminate\Console\Command;

class VerifyAuditChains extends Command
{
    protected $signature = 'audit:verify {--chain= : Verify only this chain key (organization id or "platform")}';

    protected $description = 'Verify the integrity of audit hash chains';

    public function handle(AuditLogger $logger): int
    {
        $chains = $this->option('chain')
            ? [$this->option('chain')]
            : AuditLog::query()->distinct()->pluck('chain_key')->all();

        $failed = false;
        foreach ($chains as $chain) {
            $result = $logger->verify($chain);
            if ($result['valid']) {
                $this->info("{$chain}: OK ({$result['checked']} rows)");
            } else {
                $failed = true;
                $this->error("{$chain}: BROKEN at seq {$result['broken_at']}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
