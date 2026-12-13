<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\Models\IntegrationCheckpoint;
use App\Modules\Integration\Models\IntegrationConflict;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationEvent;
use Illuminate\Database\Eloquent\Builder;

/** Reading events (pull), recording acknowledgements, the retry schedule, the dead-letter rule and the per-connection checkpoint. Used by every transport. */
class EventStreams
{
    private const OPEN = ['pending', 'delivered', 'failed'];

    /**
     * Events to give a puller: new ones after the cursor, plus ones due for another try (a failed acknowledgement whose backoff has passed, or a
     * pulled event nobody acknowledged in time). Marks them delivered.
     *
     * @return array{events: array<int, array>, next_cursor: int, has_more: bool}
     */
    public function pull(IntegrationConnection $c, ?int $cursor, int $limit, int $waitSeconds = 0): array
    {
        $cursor ??= $this->checkpoint($c)->last_acked_sequence;
        $limit = max(1, min(100, $limit));
        $deadline = microtime(true) + max(0, min(25, $waitSeconds));
        do {
            $rows = $this->due($c, $cursor)->orderBy('sequence')->limit($limit + 1)->get();
            if ($rows->isNotEmpty() || microtime(true) >= $deadline) {
                break;
            }
            sleep(1);
        } while (true);

        $page = $rows->take($limit);
        foreach ($page as $event) {
            $event->forceFill(['status' => 'delivered', 'delivered_at' => now(), 'attempts' => $event->attempts + 1])->save();
        }

        return ['events' => $page->map->envelope()->values()->all(), 'next_cursor' => (int) ($page->max('sequence') ?? $cursor), 'has_more' => $rows->count() > $limit];
    }

    private function due(IntegrationConnection $c, int $cursor): Builder
    {
        $redeliver = now()->subMinutes((int) config('salora.integration.pull_redeliver_after_minutes', 5));

        return IntegrationEvent::query()->where('connection_id', $c->id)->where('direction', 'outbound')->where(function (Builder $q) use ($cursor, $redeliver) {
            $q->where(fn ($n) => $n->where('sequence', '>', $cursor)->whereIn('status', ['pending', 'delivered']))
                ->orWhere(fn ($n) => $n->where('status', 'failed')->where('next_attempt_at', '<=', now()))
                ->orWhere(fn ($n) => $n->where('status', 'delivered')->where('delivered_at', '<=', $redeliver));
        });
    }

    /**
     * Records one acknowledgement. Idempotent: an unknown or already acknowledged event is not an error.
     *
     * @param  'received'|'processed'|'failed'  $result
     */
    public function acknowledge(IntegrationConnection $c, string $eventId, string $result, ?string $errorCode = null): string
    {
        $event = IntegrationEvent::query()->where('connection_id', $c->id)->where('direction', 'outbound')->where('event_id', $eventId)->first();
        if (! $event) {
            return 'unknown';
        }
        if ($event->status === 'acknowledged') {
            if ($result === 'processed' && ! $event->processed_at) {
                $event->forceFill(['processed_at' => now()])->save();
            }

            return 'duplicate';
        }
        if (in_array($event->status, ['dead', 'expired'], true)) {
            return 'closed';
        }
        if ($result === 'failed') {
            $this->failed($event, $errorCode ?: 'receiver_failed');
        } else {
            $event->forceFill(['status' => 'acknowledged', 'acknowledged_at' => now(), 'processed_at' => $result === 'processed' ? now() : null, 'last_error' => null, 'next_attempt_at' => null])->save();
            $c->forceFill(['last_success_at' => now()])->save();
        }
        $this->advanceCheckpoint($c);

        return $result;
    }

    /** A failed attempt: back off (1, 2, 4, 8, 16, 32, 60 minutes with jitter, then hourly) until the give-up age, then dead-letter. */
    public function failed(IntegrationEvent $event, string $errorClass): void
    {
        $event->refresh();
        $attempts = max($event->attempts, 1);
        if ($event->expires_at && $event->expires_at->isPast()) {
            $this->deadLetter($event, $errorClass);

            return;
        }
        $schedule = (array) config('salora.integration.retry_minutes', [1, 2, 4, 8, 16, 32, 60]);
        $minutes = $schedule[$attempts - 1] ?? 60;
        $seconds = (int) round($minutes * 60 * (1 + random_int(-10, 10) / 100));
        $event->forceFill(['status' => 'failed', 'last_error' => mb_substr($errorClass, 0, 60), 'next_attempt_at' => now()->addSeconds($seconds)])->save();
    }

    public function deadLetter(IntegrationEvent $event, string $reason): void
    {
        $event->forceFill(['status' => 'dead', 'last_error' => mb_substr($reason, 0, 60), 'next_attempt_at' => null])->save();
        if (! IntegrationConflict::query()->where('event_row_id', $event->id)->where('kind', 'dead_letter')->exists()) {
            IntegrationConflict::query()->create(['connection_id' => $event->connection_id, 'event_row_id' => $event->id, 'kind' => 'dead_letter',
                'local_summary' => "Event {$event->type} ({$event->event_id}) could not be delivered", 'remote_summary' => 'Last error: '.$reason, 'status' => 'open']);
        }
        $this->advanceCheckpoint(IntegrationConnection::query()->findOrFail($event->connection_id));
    }

    /** Events that stayed open past the give-up age are dead-lettered (covers pull connectors that never came back). */
    public function sweepExpired(): int
    {
        $n = 0;
        foreach (IntegrationEvent::query()->where('direction', 'outbound')->whereIn('status', self::OPEN)->where('expires_at', '<', now())->get() as $event) {
            $this->deadLetter($event, 'not_delivered_in_time');
            $n++;
        }

        return $n;
    }

    public function checkpoint(IntegrationConnection $c, string $stream = 'events'): IntegrationCheckpoint
    {
        return IntegrationCheckpoint::query()->firstOrCreate(['connection_id' => $c->id, 'stream' => $stream], ['last_acked_sequence' => 0]);
    }

    /** The checkpoint is the highest sequence below which nothing is still open: a restarted puller resumes from there, losing nothing. */
    private function advanceCheckpoint(IntegrationConnection $c): void
    {
        $lowestOpen = IntegrationEvent::query()->where('connection_id', $c->id)->where('direction', 'outbound')->whereIn('status', self::OPEN)->min('sequence');
        $position = $lowestOpen !== null ? (int) $lowestOpen - 1 : (int) IntegrationEvent::query()->where('connection_id', $c->id)->where('direction', 'outbound')->max('sequence');
        $cp = $this->checkpoint($c);
        if ($position > $cp->last_acked_sequence) {
            $cp->forceFill(['last_acked_sequence' => $position, 'last_success_at' => now()])->save();
        }
    }
}
