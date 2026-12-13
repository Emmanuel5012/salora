<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Domains\DomainException;
use App\Modules\Platform\Domains\DomainRegistry;
use App\Modules\Platform\Models\TenantDomain;
use Illuminate\Console\Command;

/**
 * Scheduled domain work. verify-pending retries the DNS and certificate checks for domains that are not active yet (DNS takes time),
 * check-certificates looks at the certificate of every active domain, maintain expires stale verifications and releases old removals.
 */
class DomainUpkeep extends Command
{
    protected $signature = 'domains:upkeep {task : verify-pending | check-certificates | maintain}';

    protected $description = 'Scheduled work on customer domains (verification retries, certificate checks, expiry and release).';

    public function handle(DomainRegistry $registry): int
    {
        $task = (string) $this->argument('task');
        if ($task === 'maintain') {
            $this->info('Expired: '.$registry->expireStale().', released: '.$registry->releaseRemoved());

            return self::SUCCESS;
        }
        $statuses = match ($task) {
            'verify-pending' => ['pending_verification', 'ownership_verified', 'certificate_pending'],
            'check-certificates' => ['active'],
            default => null,
        };
        if ($statuses === null) {
            $this->error('Unknown task.');

            return self::FAILURE;
        }
        $done = 0;
        foreach (TenantDomain::query()->whereIn('status', $statuses)->get() as $domain) {
            try {
                $task === 'check-certificates' ? $registry->checkCertificate($domain) : $registry->verify($domain);
                $done++;
            } catch (DomainException $e) {
                $this->warn("{$domain->hostname}: {$e->getMessage()}");
            } catch (\Throwable $e) {
                report($e);
                $this->warn("{$domain->hostname}: an unexpected error was reported.");
            }
        }
        $this->info("Checked {$done} domain(s).");

        return self::SUCCESS;
    }
}
