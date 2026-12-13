<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationEvent;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The inbox: an event id is recorded BEFORE it is processed. Delivery is at-least-once, so the same event can arrive twice; the second arrival
 * finds the row and is reported as a duplicate, so processing is once in effect.
 */
class EventInbox
{
    /** @return array{event: IntegrationEvent, duplicate: bool} */
    public function record(IntegrationConnection $connection, string $eventId, string $type, array $data, int $version = 1, ?string $aggregateType = null, ?string $aggregateId = null): array
    {
        $existing = IntegrationEvent::query()->where('connection_id', $connection->id)->where('direction', 'inbound')->where('event_id', $eventId)->first();
        if ($existing) {
            return ['event' => $existing, 'duplicate' => true];
        }
        try {
            $event = IntegrationEvent::query()->create(['connection_id' => $connection->id, 'direction' => 'inbound', 'event_id' => $eventId, 'type' => $type, 'schema_version' => $version,
                'aggregate_type' => $aggregateType, 'aggregate_id' => $aggregateId, 'payload' => $data, 'status' => 'pending', 'occurred_at' => now()]);
        } catch (UniqueConstraintViolationException) {          // another worker recorded it between our check and our insert
            return ['event' => IntegrationEvent::query()->where('connection_id', $connection->id)->where('direction', 'inbound')->where('event_id', $eventId)->firstOrFail(), 'duplicate' => true];
        }

        return ['event' => $event, 'duplicate' => false];
    }

    public function markProcessed(IntegrationEvent $event): void
    {
        $event->forceFill(['status' => 'acknowledged', 'acknowledged_at' => now(), 'processed_at' => now()])->save();
    }
}
