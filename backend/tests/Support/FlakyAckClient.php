<?php

namespace Tests\Support;

use App\Modules\Integration\Connector\ConnectorClient;

/** A connector client that "loses power" right before its acknowledgement when a flag file exists: the decision was sent, the ack never was. */
class FlakyAckClient extends ConnectorClient
{
    public function ack(array $acks): array
    {
        $flag = getenv('HARNESS_CRASH_FLAG');
        if ($flag && is_file($flag)) {
            unlink($flag);
            exit(9);
        }

        return parent::ack($acks);
    }
}
