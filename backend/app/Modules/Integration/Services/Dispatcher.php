<?php

namespace App\Modules\Integration\Services;

use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationEvent;
use App\Modules\Integration\Models\IntegrationWebhook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Delivers due outbound events over the push and in-process transports (a pull connector collects its own). One delivery log row per attempt
 * records status, timing and error class, never a request or response body. Failures follow the retry schedule in EventStreams.
 */
class Dispatcher
{
    public function __construct(
        private readonly EventStreams $streams,
        private readonly WebhookSigner $signer,
        private readonly ConnectionRegistry $registry,
        private readonly InProcessTransport $inProcess,
    ) {}

    /** @return array{attempted: int, delivered: int, failed: int, dead: int} */
    public function run(int $limit = 200): array
    {
        $stats = ['attempted' => 0, 'delivered' => 0, 'failed' => 0, 'dead' => 0];
        $stats['dead'] += $this->streams->sweepExpired();

        $events = IntegrationEvent::query()->where('direction', 'outbound')->whereIn('status', ['pending', 'failed'])->where('next_attempt_at', '<=', now())
            ->whereIn('connection_id', IntegrationConnection::query()->whereIn('transport', ['push_webhook', 'in_process'])->whereIn('status', ['active', 'degraded', 'offline'])->select('id'))
            ->orderBy('connection_id')->orderBy('sequence')->limit($limit)->get();

        $blocked = [];                                                // a connection that just failed is not tried again in this run: events stay in order
        foreach ($events as $event) {
            if (isset($blocked[$event->connection_id])) {
                continue;
            }
            $connection = IntegrationConnection::query()->find($event->connection_id);
            if (! $connection) {
                continue;
            }
            $stats['attempted']++;
            $ok = $this->deliver($connection, $event);
            $event->refresh();
            if ($ok) {
                $stats['delivered']++;
            } else {
                $event->status === 'dead' ? $stats['dead']++ : $stats['failed']++;
                $blocked[$event->connection_id] = true;
            }
        }

        return $stats;
    }

    private function deliver(IntegrationConnection $c, IntegrationEvent $event): bool
    {
        $event->forceFill(['attempts' => $event->attempts + 1, 'delivered_at' => now()])->save();      // status stays pending until a result is known, so a crash here retries
        $start = microtime(true);
        $httpStatus = null;
        $errorClass = null;
        $acks = null;

        try {
            [$httpStatus, $acks, $errorClass] = $c->transport === 'in_process' ? $this->viaInProcess($c, $event) : $this->viaWebhook($c, $event);
        } catch (\Throwable $e) {
            $errorClass = Str::snake(class_basename($e));
        }
        DB::table('integration_delivery_logs')->insert(['id' => (string) Str::ulid(), 'connection_id' => $c->id, 'event_row_id' => $event->id, 'attempt' => $event->attempts, 'transport' => $c->transport,
            'http_status' => $httpStatus, 'duration_ms' => (int) round((microtime(true) - $start) * 1000), 'error_class' => $errorClass, 'created_at' => now()]);

        if ($errorClass !== null || $acks === null) {
            $this->streams->failed($event, $errorClass ?? 'no_ack');

            return false;
        }
        $mine = collect($acks)->firstWhere('event_id', $event->event_id);
        $result = $mine['result'] ?? null;
        if (! in_array($result, ['received', 'processed'], true)) {
            $this->streams->failed($event, $result === 'failed' ? (string) ($mine['error_code'] ?? 'receiver_failed') : 'no_ack');

            return false;
        }
        $this->streams->acknowledge($c, $event->event_id, $result);
        IntegrationWebhook::query()->where('connection_id', $c->id)->update(['last_delivery_at' => now()]);

        return true;
    }

    /** @return array{0: ?int, 1: ?array, 2: ?string} */
    private function viaWebhook(IntegrationConnection $c, IntegrationEvent $event): array
    {
        $hook = IntegrationWebhook::query()->where('connection_id', $c->id)->where('status', 'active')->first();
        $secrets = $this->registry->signingSecrets($c);
        if (! $hook || $secrets === []) {
            return [null, null, 'no_webhook'];
        }
        if ($hook->event_types !== null && ! in_array($event->type, $hook->event_types, true)) {
            return [200, [['event_id' => $event->event_id, 'result' => 'received']], null];       // not subscribed: nothing to deliver, treated as received
        }
        $raw = json_encode($event->envelope(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response = Http::timeout((int) config('salora.integration.webhook_timeout_seconds', 10))->withOptions(['allow_redirects' => false])
            ->withHeaders(['Salora-Signature' => $this->signer->header($secrets, $raw), 'Salora-Event-Id' => $event->event_id, 'User-Agent' => 'Salora-Integration/1'])
            ->withBody($raw, 'application/json')->post($hook->url);
        $status = $response->status();
        if (! $response->successful()) {
            return [$status, null, $status >= 500 ? 'http_5xx' : 'http_'.($status >= 300 && $status < 400 ? '3xx' : '4xx')];
        }
        $body = $response->json();

        return [$status, is_array($body['acks'] ?? null) ? $body['acks'] : null, null];
    }

    /** @return array{0: ?int, 1: ?array, 2: ?string} */
    private function viaInProcess(IntegrationConnection $c, IntegrationEvent $event): array
    {
        if (! $this->inProcess->has($c->organization_id)) {
            return [null, null, 'no_receiver'];
        }
        $ack = $this->inProcess->deliver($c->organization_id, $event->envelope());

        return [null, [['event_id' => $event->event_id] + $ack], null];
    }
}
