<?php

namespace App\Modules\Platform\Console;

use App\Modules\Platform\Services\SubscriptionBilling;
use Illuminate\Console\Command;

class BillSubscriptions extends Command
{
    protected $signature = 'platform:bill-subscriptions';

    protected $description = 'Invoice every subscription whose period has ended, and move the period on (safe to run again).';

    public function handle(SubscriptionBilling $billing): int
    {
        $this->info('Invoices issued: '.$billing->billDue());

        return self::SUCCESS;
    }
}
