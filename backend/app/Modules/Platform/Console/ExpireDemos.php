<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Models\Organization;
use Illuminate\Console\Command;

/** Suspends demo organizations whose time is up. Nothing is deleted: a platform operator can extend the demo and the data is still there. */
class ExpireDemos extends Command
{
    protected $signature = 'platform:expire-demos';

    protected $description = 'Suspend demo organizations that have passed their expiry time (data is kept; extend a demo to bring it back).';

    public function handle(): int
    {
        $count = 0;
        Organization::query()->whereNotNull('demo_expires_at')->where('demo_expires_at', '<=', now())->whereIn('status', Organization::ACTIVE_STATUSES)
            ->each(function (Organization $org) use (&$count) {
                $org->status = 'suspended';
                $org->save();
                $count++;
            });
        $this->info("Suspended {$count} expired demo organization(s).");

        return self::SUCCESS;
    }
}
