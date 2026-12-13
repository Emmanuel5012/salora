<?php

namespace App\Modules\Integration\Console;

use App\Modules\Integration\Connector\BookingHandler;
use App\Modules\Integration\Connector\ConnectorClient;
use App\Modules\Integration\Connector\ConnectorException;
use App\Modules\Integration\Connector\ConnectorRunner;
use Illuminate\Console\Command;

/**
 * The hospital deployment's connector: it calls OUT to the central platform, so the hospital needs no open port, no public address and no
 * inbound firewall rule. Configure CONNECTOR_CENTRAL_URL, CONNECTOR_CLIENT_ID and CONNECTOR_CLIENT_SECRET in the hospital's environment.
 */
class ConnectorRun extends Command
{
    protected $signature = 'connector:run {--once : do one pass and stop} {--sleep=5 : seconds between passes} {--max-passes= : stop after this many passes}';

    protected $description = 'Run the outbound integration connector (heartbeat, pull events, send decisions, acknowledge).';

    public function handle(): int
    {
        try {
            $client = ConnectorClient::fromConfig();
        } catch (ConnectorException $e) {
            $this->error($e->errorCode.': '.$e->getMessage());

            return self::FAILURE;
        }
        $handlerClass = config('salora.connector.handler');
        $runner = new ConnectorRunner($client, app($handlerClass));
        $passes = 0;
        do {
            $r = $runner->runOnce();
            $passes++;
            $this->line(sprintf('pulled=%d handled=%d skipped=%d decisions_sent=%d errors=%d', $r['pulled'], $r['handled'], $r['skipped'], $r['decisions_sent'], count($r['errors'])));
            foreach ($r['errors'] as $e) {
                $this->warn($e);
            }
            if ($this->option('once') || ($this->option('max-passes') && $passes >= (int) $this->option('max-passes'))) {
                return $r['errors'] ? self::FAILURE : self::SUCCESS;
            }
            sleep(max(1, (int) $this->option('sleep')));
        } while (true);
    }
}
