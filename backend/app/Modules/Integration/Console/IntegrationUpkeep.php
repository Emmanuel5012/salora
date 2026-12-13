<?php

namespace App\Modules\Integration\Console;

use App\Modules\Integration\Services\Dispatcher;
use App\Modules\Integration\Services\HealthMonitor;
use Illuminate\Console\Command;

/** Scheduled gateway work: `dispatch` delivers due events (push and in-process), `monitor` applies the heartbeat rule to connection status. */
class IntegrationUpkeep extends Command
{
    protected $signature = 'integration:upkeep {task : dispatch | monitor}';

    protected $description = 'Scheduled integration gateway work (event delivery, connection health).';

    public function handle(Dispatcher $dispatcher, HealthMonitor $monitor): int
    {
        switch ((string) $this->argument('task')) {
            case 'dispatch':
                $r = $dispatcher->run();
                $this->info("Attempted {$r['attempted']}, delivered {$r['delivered']}, failed {$r['failed']}, dead-lettered {$r['dead']}.");

                return self::SUCCESS;
            case 'monitor':
                $this->info('Connections changed status: '.$monitor->sweep());

                return self::SUCCESS;
        }
        $this->error('Unknown task.');

        return self::FAILURE;
    }
}
