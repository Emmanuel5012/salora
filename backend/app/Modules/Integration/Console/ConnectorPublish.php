<?php

namespace App\Modules\Integration\Console;

use App\Modules\Integration\Connector\ConnectorClient;
use App\Modules\Integration\Connector\ConnectorException;
use Illuminate\Console\Command;

/**
 * Publishes the hospital's public profile and catalogue from a JSON file the hospital's administrator prepared and authorized:
 * {"profile": {"external_id": "...", ...profile fields}, "items": [{"kind": "...", "external_id": "...", ...}], }.
 */
class ConnectorPublish extends Command
{
    protected $signature = 'connector:publish {file : JSON file with "profile" and optional "items"}';

    protected $description = 'Publish the hospital profile and catalogue to the central platform.';

    public function handle(): int
    {
        $doc = json_decode((string) @file_get_contents((string) $this->argument('file')), true);
        if (! is_array($doc) || empty($doc['profile']['external_id'])) {
            $this->error('The file must hold {"profile": {"external_id": ..., ...}, "items": [...]}.');

            return self::FAILURE;
        }
        try {
            $client = ConnectorClient::fromConfig();
            $p = $doc['profile'];
            $id = $p['external_id'];
            unset($p['external_id']);
            $r = $client->putProfile($id, $p);
            $this->line("profile {$id}: {$r['outcome']} ({$r['status']})");
            foreach ($doc['items'] ?? [] as $item) {
                $kind = $item['kind'];
                $eid = $item['external_id'];
                unset($item['kind'], $item['external_id']);
                $item['profile_external_id'] = $id;
                $r = $client->putItem($kind, $eid, $item);
                $this->line("{$kind} {$eid}: {$r['outcome']}");
            }
        } catch (ConnectorException $e) {
            $this->error($e->errorCode.': '.$e->getMessage().($e->details ? ' '.json_encode($e->details) : ''));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
