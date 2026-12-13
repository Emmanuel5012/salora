<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The transactional outbox. Call publish() INSIDE the database transaction of the change that caused the event, so the change and its event
 * commit together or not at all; a crash afterwards leaves a pending row that the dispatcher (or a pull) will still deliver.
 */
class EventOutbox
{
    /** @param string|null $idempotencyKey a repeat with the same key returns the first event instead of creating another */
    public function publish(IntegrationConnection $connection, string $type, array $data, ?string $aggregateType = null, ?string $aggregateId = null, ?string $idempotencyKey = null, int $version = 1): IntegrationEvent
    {
        EventTypes::validate($type, $version, $data);
        if ($connection->status === 'revoked') {
            throw new IntegrationException('invalid_state', 'A revoked connection receives no events.', 409);
        }

        return DB::transaction(function () use ($connection, $type, $data, $aggregateType, $aggregateId, $idempotencyKey, $version) {
            if ($idempotencyKey !== null) {
                $existing = IntegrationEvent::query()->where('connection_id', $connection->id)->where('direction', 'outbound')->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $existing;
                }
            }
            // The next sequence number is taken under a lock on the connection row, so two writers never share one.
            $locked = IntegrationConnection::query()->whereKey($connection->id)->lockForUpdate()->firstOrFail();
            $sequence = $locked->last_sequence + 1;
            $locked->forceFill(['last_sequence' => $sequence])->save();

            return IntegrationEvent::query()->create([
                'connection_id' => $connection->id, 'direction' => 'outbound', 'event_id' => (string) Str::uuid(), 'sequence' => $sequence, 'type' => $type, 'schema_version' => $version,
                'aggregate_type' => $aggregateType, 'aggregate_id' => $aggregateId, 'payload' => $data, 'status' => 'pending', 'next_attempt_at' => now(), 'expires_at' => now()->addHours((int) config('salora.integration.give_up_after_hours', 24)), 'idempotency_key' => $idempotencyKey, 'occurred_at' => now(),
            ]);
        });
    }
}
