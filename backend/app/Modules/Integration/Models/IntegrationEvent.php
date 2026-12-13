<?php

namespace App\Modules\Integration\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * The transactional outbox and inbox. Identity, type and payload never change after creation (enforced here: the model refuses to change them);
 * only delivery state does. The payload is encrypted at rest.
 */
class IntegrationEvent extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    private const IMMUTABLE = ['connection_id', 'direction', 'event_id', 'sequence', 'type', 'schema_version', 'aggregate_type', 'aggregate_id', 'payload', 'occurred_at'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'next_attempt_at' => 'datetime', 'delivered_at' => 'datetime', 'acknowledged_at' => 'datetime', 'processed_at' => 'datetime', 'expires_at' => 'datetime', 'occurred_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $event) {
            foreach (self::IMMUTABLE as $field) {
                if ($event->isDirty($field)) {
                    throw new \LogicException("An integration event's {$field} cannot be changed.");
                }
            }
        });
    }

    /** The envelope sent to a hospital (the same for pull, push and in-process). */
    public function envelope(): array
    {
        return ['event_id' => $this->event_id, 'type' => $this->type, 'schema_version' => $this->schema_version, 'sequence' => $this->sequence,
            'occurred_at' => $this->occurred_at->utc()->format('Y-m-d\TH:i:s\Z'), 'data' => $this->payload];
    }
}
