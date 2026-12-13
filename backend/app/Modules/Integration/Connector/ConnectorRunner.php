<?php

namespace App\Modules\Integration\Connector;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One pass of the outbound connector: send a heartbeat, deliver any decisions still waiting to go out, pull events from where the hub's
 * checkpoint says we stopped, handle each one at most once (a local record of processed event ids), then acknowledge.
 *
 * Crash safety: handling an event and writing the decision it produced happen in one LOCAL transaction together with the "processed" record.
 * Anything that crashes afterwards is recovered on the next pass: unsent decisions are re-sent (same idempotency key, so the hub answers with the
 * first outcome) and an event the hub offers again is recognised as already handled and only acknowledged.
 */
class ConnectorRunner
{
    public function __construct(private readonly ConnectorClient $client, private readonly BookingHandler $handler) {}

    /** @return array{pulled: int, handled: int, skipped: int, decisions_sent: int, errors: array<int, string>} */
    public function runOnce(): array
    {
        $stats = ['pulled' => 0, 'handled' => 0, 'skipped' => 0, 'decisions_sent' => 0, 'errors' => []];
        try {
            $this->client->heartbeat((string) config('salora.connector.software_version', '1.0.0'), (int) DB::table('connector_outbox')->where('status', 'pending')->count());
            $stats['decisions_sent'] += $this->flushOutbox($stats['errors']);

            $cursor = DB::table('connector_state')->where('key', 'cursor')->value('value');
            $page = $this->client->events($cursor !== null ? (int) $cursor : null);
            $acks = [];
            foreach ($page['events'] as $event) {
                $stats['pulled']++;
                $result = $this->handle($event);
                $stats[$result === 'skipped' ? 'skipped' : 'handled']++;
                $acks[] = $result === 'failed' ? ['event_id' => $event['event_id'], 'result' => 'failed', 'error_code' => 'handler_error'] : ['event_id' => $event['event_id'], 'result' => 'processed'];
            }
            // Decisions produced by this pass go out before the acknowledgement; if we die between the two, the next pass sends them.
            $stats['decisions_sent'] += $this->flushOutbox($stats['errors']);
            if ($acks) {
                $this->client->ack($acks);
            }
            if ($page['events']) {
                DB::table('connector_state')->updateOrInsert(['key' => 'cursor'], ['value' => (string) $page['next_cursor']]);
            }
        } catch (ConnectorException $e) {
            $stats['errors'][] = $e->errorCode.': '.$e->getMessage();
        }

        return $stats;
    }

    /** @return 'handled'|'skipped'|'failed' */
    private function handle(array $event): string
    {
        if (DB::table('connector_processed_events')->where('event_id', $event['event_id'])->exists()) {
            return 'skipped';                                          // seen before (the hub offered it again): do not process twice
        }
        try {
            DB::transaction(function () use ($event) {
                $data = $event['data'];
                switch ($event['type']) {
                    case 'booking.requested':
                        $decision = $this->handler->onBookingRequested($data);
                        if ($decision !== null) {
                            DB::table('connector_outbox')->insert(['id' => (string) Str::ulid(), 'kind' => 'decision', 'booking_id' => $data['booking_id'], 'payload' => json_encode($decision),
                                'idempotency_key' => 'decision-'.$data['booking_id'], 'status' => 'pending', 'attempts' => 0, 'created_at' => now(), 'updated_at' => now()]);
                        }
                        break;
                    case 'booking.cancelled_by_visitor':
                        $this->handler->onBookingCancelled($data);
                        break;
                    case 'booking.expired':
                        $this->handler->onBookingExpired($data);
                        break;
                    default:
                        // Events this version does not act on (profile review, notices, suspension) are recorded and acknowledged.
                        break;
                }
                DB::table('connector_processed_events')->insert(['event_id' => $event['event_id'], 'type' => $event['type'], 'processed_at' => now()]);
            });

            return 'handled';
        } catch (\Throwable $e) {
            report($e);

            return 'failed';
        }
    }

    /** @param array<int, string> $errors */
    private function flushOutbox(array &$errors): int
    {
        $sent = 0;
        foreach (DB::table('connector_outbox')->where('status', 'pending')->orderBy('created_at')->orderBy('id')->get() as $row) {
            try {
                $this->client->decide($row->booking_id, json_decode($row->payload, true), $row->idempotency_key);
                DB::table('connector_outbox')->where('id', $row->id)->update(['status' => 'sent', 'sent_at' => now(), 'attempts' => $row->attempts + 1, 'updated_at' => now()]);
                $sent++;
            } catch (ConnectorException $e) {
                if (! $e->isTransient()) {
                    // The hub refused for good (already decided, expired, invalid): retrying cannot help, so stop and keep the reason for a person.
                    DB::table('connector_outbox')->where('id', $row->id)->update(['status' => 'closed', 'last_error' => mb_substr($e->errorCode, 0, 60), 'attempts' => $row->attempts + 1, 'updated_at' => now()]);
                    $errors[] = "{$row->booking_id}: {$e->errorCode}";

                    continue;
                }
                DB::table('connector_outbox')->where('id', $row->id)->update(['attempts' => $row->attempts + 1, 'last_error' => mb_substr($e->errorCode, 0, 60), 'updated_at' => now()]);
                throw $e;                                              // transient: stop this pass; the next pass tries again, in order
            }
        }

        return $sent;
    }
}
