<?php

namespace App\Modules\Communication\Console;

use App\Modules\Communication\Services\MessageDispatcher;
use Illuminate\Console\Command;

class DispatchMessages extends Command
{
    protected $signature = 'messages:dispatch {--limit=200}';

    protected $description = 'Deliver queued email and SMS from the outbox.';

    public function handle(MessageDispatcher $dispatcher): int
    {
        $r = $dispatcher->dispatch((int) $this->option('limit'));
        $this->info("sent {$r['sent']}, logged {$r['logged']}, failed {$r['failed']}, will retry {$r['retry']}");

        return self::SUCCESS;
    }
}
