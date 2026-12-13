<?php

namespace Tests\Feature;

use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Models\IntegrationConflict;
use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\IntegrationEvent;
use App\Modules\Integration\Services\ConnectionRegistry;
use App\Modules\Integration\Services\Dispatcher;
use App\Modules\Integration\Services\EventInbox;
use App\Modules\Integration\Services\EventOutbox;
use App\Modules\Integration\Services\EventStreams;
use App\Modules\Integration\Services\HealthMonitor;
use App\Modules\Integration\Services\InProcessTransport;
use App\Modules\Integration\Services\WebhookSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\MakesConnections;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Delivery phase 2: signing, the outbox and inbox, pull, push with retry and dead-letter, the in-process transport, heartbeat status (G, E ids). */
class GatewayEventsTest extends TestCase
{
    use MakesConnections, MakesTenants, RefreshDatabase;

    private $orgA;

    private $orgB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->orgA = $this->makeOrg('Org A', 'professional');
        $this->orgB = $this->makeOrg('Org B', 'professional');
    }

    /** Http::fake() adds stubs and the first match wins, so a test that changes its mind needs a clean client first. */
    private function fakeHttp(array $stubs): void
    {
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
        Http::fake($stubs);
    }

    private function outbox(): EventOutbox
    {
        return app(EventOutbox::class);
    }

    private function notice(IntegrationConnection $c, string $text = 'hello', ?string $key = null): IntegrationEvent
    {
        return $this->outbox()->publish($c, 'platform.notice', ['message' => $text, 'severity' => 'info'], null, null, $key);
    }

    /** A push connection with a registered webhook; returns [connection, signing secret]. */
    private function pushConnection($org): array
    {
        [$c] = $this->makeConnection($org, 'push_webhook');
        $r = app(ConnectionRegistry::class)->registerWebhook($c, 'https://hms.stmarys.com.ng/hooks', null);

        return [$c, $r['signing_secret']];
    }

    private function ackAll(): \Closure
    {
        return fn (HttpRequest $r) => Http::response(['acks' => [['event_id' => $r->header('Salora-Event-Id')[0], 'result' => 'processed']]], 200);
    }

    // ---------------------------------------------------------------- signing and replay

    public function test_signature_verifies_over_the_raw_body_in_constant_time_terms(): void
    {
        $s = new WebhookSigner;
        $body = '{"event_id":"e1","data":{"a":1}}';
        $header = $s->sign('whsec_secret', $body, 1_700_000_000);
        $this->assertMatchesRegularExpression('/^t=1700000000,v1=[0-9a-f]{64}$/', $header);
        $s->verify($header, $body, ['whsec_secret'], 1_700_000_100);
        $this->assertTrue(true);
    }

    public function test_a_tampered_body_a_wrong_secret_and_a_malformed_header_are_refused(): void
    {
        $s = new WebhookSigner;
        $header = $s->sign('whsec_secret', '{"a":1}', 1_700_000_000);
        foreach ([['{"a":2}', ['whsec_secret']], ['{"a":1}', ['whsec_other']], ['{"a":1}', []]] as [$body, $secrets]) {
            try {
                $s->verify($header, $body, $secrets, 1_700_000_001);
                $this->fail('Accepted a bad signature.');
            } catch (IntegrationException $e) {
                $this->assertSame('signature_invalid', $e->errorCode);
            }
        }
        foreach (['', 'garbage', 't=abc,v1=00', 't=1700000000', 'v1=00'] as $bad) {
            try {
                $s->verify($bad, '{"a":1}', ['whsec_secret'], 1_700_000_001);
                $this->fail("Accepted header: $bad");
            } catch (IntegrationException $e) {
                $this->assertSame('signature_invalid', $e->errorCode);
            }
        }
    }

    public function test_an_old_or_future_signature_is_outside_the_replay_window(): void
    {
        $s = new WebhookSigner;
        $header = $s->sign('whsec_secret', 'x', 1_700_000_000);
        $s->verify($header, 'x', ['whsec_secret'], 1_700_000_299);
        foreach ([1_700_000_301, 1_699_999_600] as $now) {
            try {
                $s->verify($header, 'x', ['whsec_secret'], $now);
                $this->fail('Accepted outside the window.');
            } catch (IntegrationException $e) {
                $this->assertSame('timestamp_out_of_window', $e->errorCode);
            }
        }
    }

    public function test_during_rotation_a_request_carries_two_signatures_and_either_secret_verifies(): void
    {
        $s = new WebhookSigner;
        $header = $s->header(['whsec_old', 'whsec_new'], 'body', 1_700_000_000);
        $this->assertSame(2, substr_count($header, 'v1='));
        $s->verify($header, 'body', ['whsec_old'], 1_700_000_001);
        $s->verify($header, 'body', ['whsec_new'], 1_700_000_001);
        $this->assertTrue(true);
    }

    // ---------------------------------------------------------------- the outbox

    public function test_e1_events_get_a_per_connection_increasing_sequence(): void
    {
        [$a] = $this->makeConnection($this->orgA);
        [$b] = $this->makeConnection($this->orgB);
        $this->assertSame([1, 2, 3], [$this->notice($a)->sequence, $this->notice($a)->sequence, $this->notice($a)->sequence]);
        $this->assertSame(1, $this->notice($b)->sequence, "Another connection's sequence is its own.");
    }

    public function test_e1_an_event_is_written_with_the_change_that_caused_it_or_not_at_all(): void
    {
        [$a] = $this->makeConnection($this->orgA);
        try {
            DB::transaction(function () use ($a) {
                $this->notice($a, 'rolled back');
                throw new \RuntimeException('the business change failed');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, IntegrationEvent::query()->where('connection_id', $a->id)->count(), 'No change committed, so no event.');

        DB::transaction(fn () => $this->notice($a, 'committed'));
        $this->assertSame(1, IntegrationEvent::query()->where('connection_id', $a->id)->count());
        $this->assertSame(1, $a->refresh()->last_sequence, 'The sequence number rolled back with it.');
    }

    public function test_e1_a_pending_event_survives_a_crash_before_delivery(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $e = $this->notice($c);
        // The "crash": nothing ran the dispatcher. The row is still pending and the next run delivers it.
        $this->assertSame('pending', $e->refresh()->status);
        $this->fakeHttp(['*' => $this->ackAll()]);
        $stats = app(Dispatcher::class)->run();
        $this->assertSame(1, $stats['delivered']);
        $this->assertSame('acknowledged', $e->refresh()->status);
    }

    public function test_e1_a_repeat_with_the_same_idempotency_key_creates_one_event(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        $one = $this->notice($c, 'x', 'booking-1-requested');
        $two = $this->notice($c, 'x', 'booking-1-requested');
        $this->assertSame($one->id, $two->id);
        $this->assertSame(1, IntegrationEvent::query()->where('connection_id', $c->id)->count());
    }

    public function test_e1_unknown_types_versions_and_incomplete_data_are_refused(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        foreach ([['made.up', 1, []], ['platform.notice', 9, ['message' => 'x', 'severity' => 'info']], ['platform.notice', 1, ['message' => 'x']], ['booking.requested', 1, ['booking_id' => 'b']]] as [$type, $v, $data]) {
            try {
                $this->outbox()->publish($c, $type, $data, null, null, null, $v);
                $this->fail("Accepted $type");
            } catch (IntegrationException $e) {
                $this->assertContains($e->errorCode, ['unsupported_schema_version', 'validation_failed']);
            }
        }
        $this->assertSame(0, IntegrationEvent::query()->count());
    }

    public function test_e1_the_payload_is_encrypted_at_rest_and_identity_never_changes(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        $e = $this->notice($c, 'Visitor Ada Obi asked for a callback');
        $raw = DB::table('integration_events')->where('id', $e->id)->value('payload');
        $this->assertStringNotContainsString('Ada Obi', $raw);
        $this->assertSame('Visitor Ada Obi asked for a callback', $e->refresh()->payload['message']);
        foreach (['payload' => ['message' => 'changed', 'severity' => 'info'], 'type' => 'platform.other', 'sequence' => 99, 'event_id' => 'other'] as $field => $value) {
            try {
                $e->forceFill([$field => $value])->save();
                $this->fail("Changed $field");
            } catch (\LogicException) {
                $e->refresh();
            }
        }
        $e->forceFill(['attempts' => 2])->save();                         // delivery state may change
        $this->assertSame(2, $e->refresh()->attempts);
    }

    // ---------------------------------------------------------------- the inbox

    public function test_e2_the_same_event_id_twice_is_recorded_once_and_reported_as_a_duplicate(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        $inbox = app(EventInbox::class);
        $first = $inbox->record($c, 'evt-1', 'booking.decision', ['x' => 1]);
        $second = $inbox->record($c, 'evt-1', 'booking.decision', ['x' => 1]);
        $this->assertFalse($first['duplicate']);
        $this->assertTrue($second['duplicate']);
        $this->assertSame($first['event']->id, $second['event']->id);
        $this->assertSame(1, IntegrationEvent::query()->where('direction', 'inbound')->count());
        [$other] = $this->makeConnection($this->orgB);
        $this->assertFalse($inbox->record($other, 'evt-1', 'booking.decision', [])['duplicate'], 'Event ids are per connection.');
    }

    // ---------------------------------------------------------------- pull

    private function pull(string $token, string $query = '')
    {
        return $this->asClient($token)->getJson('/integration/v1/events'.$query);
    }

    public function test_e3_pull_returns_events_in_sequence_order_with_a_cursor_and_paging(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        foreach (['one', 'two', 'three'] as $m) {
            $this->notice($c, $m);
        }
        $t = $this->tokenFor($c, $secret);
        $page = $this->pull($t, '?limit=2')->assertOk();
        $this->assertSame(['one', 'two'], array_column(array_column($page->json('events'), 'data'), 'message'));
        $this->assertTrue($page->json('has_more'));
        $this->assertSame(2, $page->json('next_cursor'));
        $rest = $this->pull($t, '?cursor=2')->assertOk();
        $this->assertSame(['three'], array_column(array_column($rest->json('events'), 'data'), 'message'));
        $this->assertFalse($rest->json('has_more'));
        foreach (['event_id', 'type', 'schema_version', 'sequence', 'occurred_at', 'data'] as $key) {
            $this->assertArrayHasKey($key, $page->json('events.0'));
        }
        $this->assertSame('delivered', IntegrationEvent::query()->where('connection_id', $c->id)->where('sequence', 1)->value('status'));
    }

    public function test_e3_acknowledged_events_are_not_offered_again_and_acknowledging_twice_is_harmless(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $e = $this->notice($c);
        $t = $this->tokenFor($c, $secret);
        $id = $this->pull($t)->json('events.0.event_id');
        $this->assertSame($e->event_id, $id);
        $ack = ['acks' => [['event_id' => $id, 'result' => 'received']]];
        $this->assertSame('received', $this->asClient($t, $this->idem())->postJson('/integration/v1/events/ack', $ack)->json('results.0.outcome'));
        $this->assertSame('duplicate', $this->asClient($t, $this->idem())->postJson('/integration/v1/events/ack', $ack)->json('results.0.outcome'));
        $this->assertSame('unknown', $this->asClient($t, $this->idem())->postJson('/integration/v1/events/ack', ['acks' => [['event_id' => 'nope', 'result' => 'received']]])->json('results.0.outcome'));
        $this->assertCount(0, $this->pull($t, '?cursor=0')->json('events'));
        $this->assertNull($e->refresh()->processed_at);
        $this->asClient($t, $this->idem())->postJson('/integration/v1/events/ack', ['acks' => [['event_id' => $id, 'result' => 'processed']]]);
        $this->assertNotNull($e->refresh()->processed_at);
    }

    public function test_e3_an_event_nobody_acknowledges_is_offered_again_after_the_window(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $this->notice($c);
        $t = $this->tokenFor($c, $secret);
        $this->assertCount(1, $this->pull($t)->json('events'));
        $this->assertCount(0, $this->pull($t, '?cursor=1')->json('events'));          // the puller moved on
        $this->travel(6)->minutes();
        $t = $this->tokenFor($c, $secret);
        $this->assertCount(1, $this->pull($t, '?cursor=1')->json('events'), 'Unacknowledged: offered again even past the cursor.');
    }

    public function test_e3_a_failed_acknowledgement_is_retried_after_backoff_and_counts_toward_dead_letter(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $e = $this->notice($c);
        $t = $this->tokenFor($c, $secret);
        $this->pull($t);
        $this->asClient($t, $this->idem())->postJson('/integration/v1/events/ack', ['acks' => [['event_id' => $e->event_id, 'result' => 'failed', 'error_code' => 'scheduler_down']]])->assertOk();
        $e->refresh();
        $this->assertSame('failed', $e->status);
        $this->assertSame('scheduler_down', $e->last_error);
        $this->assertTrue($e->next_attempt_at->between(now()->addSeconds(50), now()->addSeconds(70)), 'About one minute, with jitter.');
        $this->assertCount(0, $this->pull($t, '?cursor=1')->json('events'), 'Not before the backoff has passed.');
        $this->travel(2)->minutes();
        $t = $this->tokenFor($c, $secret);
        $this->assertCount(1, $this->pull($t, '?cursor=1')->json('events'));
    }

    public function test_e3_the_checkpoint_marks_where_a_restarted_connector_resumes(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $events = [$this->notice($c, '1'), $this->notice($c, '2'), $this->notice($c, '3')];
        $t = $this->tokenFor($c, $secret);
        $this->pull($t);
        $streams = app(EventStreams::class);
        $streams->acknowledge($c, $events[0]->event_id, 'processed');
        $streams->acknowledge($c, $events[2]->event_id, 'processed');          // out of order: 2 is still open
        $this->assertSame(1, $streams->checkpoint($c)->last_acked_sequence, 'Never past an unacknowledged event.');
        $resumed = $this->pull($t);                                              // no cursor: resume from the checkpoint
        $this->assertSame([$events[1]->event_id], array_column($resumed->json('events'), 'event_id'));
        $streams->acknowledge($c, $events[1]->event_id, 'processed');
        $this->assertSame(3, $streams->checkpoint($c)->last_acked_sequence);
    }

    public function test_e3_a_disconnected_connector_loses_nothing_and_catches_up_in_order(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $this->notice($c, 'before');
        $t = $this->tokenFor($c, $secret);
        $first = $this->pull($t);
        $this->asClient($t, $this->idem())->postJson('/integration/v1/events/ack', ['acks' => [['event_id' => $first->json('events.0.event_id'), 'result' => 'processed']]]);
        // The hospital is offline for an hour while the hub keeps producing events.
        $this->travel(1)->hours();
        foreach (['while-offline-1', 'while-offline-2', 'while-offline-3'] as $m) {
            $this->notice($c, $m);
        }
        $this->assertSame(1, app(HealthMonitor::class)->sweep(), 'The connection is marked offline.');
        $this->assertSame('offline', $c->refresh()->status);

        // Reconnect: a heartbeat brings it back, and the pull delivers everything it missed, in order.
        $t = $this->tokenFor($c, $secret);
        $this->asClient($t, $this->idem())->postJson('/integration/v1/heartbeat', ['software_version' => '1.0.0', 'queue_depth' => 0])->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('pending_events', 3);
        $caught = $this->pull($t);
        $this->assertSame(['while-offline-1', 'while-offline-2', 'while-offline-3'], array_column(array_column($caught->json('events'), 'data'), 'message'));
        $this->assertSame([2, 3, 4], array_column($caught->json('events'), 'sequence'));
    }

    // ---------------------------------------------------------------- push

    public function test_e4_a_push_delivery_is_signed_over_the_raw_body_and_acknowledged(): void
    {
        [$c, $secret] = $this->pushConnection($this->orgA);
        $e = $this->notice($c, 'signed please');
        $this->fakeHttp(['*' => $this->ackAll()]);
        $stats = app(Dispatcher::class)->run();
        $this->assertSame(1, $stats['delivered']);
        Http::assertSent(function (HttpRequest $r) use ($secret, $e) {
            (new WebhookSigner)->verify($r->header('Salora-Signature')[0], $r->body(), [$secret]);           // the receiver's check, on the exact bytes sent
            $this->assertSame($e->event_id, $r->header('Salora-Event-Id')[0]);
            $this->assertSame('https://hms.stmarys.com.ng/hooks', $r->url());
            $this->assertSame($e->event_id, json_decode($r->body(), true)['event_id']);

            return true;
        });
        $e->refresh();
        $this->assertSame('acknowledged', $e->status);
        $this->assertNotNull($e->processed_at);
        $log = DB::table('integration_delivery_logs')->where('event_row_id', $e->id)->first();
        $this->assertSame(200, $log->http_status);
        $this->assertNull($log->error_class);
        $this->assertSame('push_webhook', $log->transport);
    }

    public function test_e4_delivery_logs_never_hold_request_or_response_bodies(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $this->notice($c, 'Visitor Ada Obi, phone 0803 000 0000');
        $this->fakeHttp(['*' => Http::response('Echo: Ada Obi 0803 000 0000', 500)]);
        app(Dispatcher::class)->run();
        $dump = json_encode(DB::table('integration_delivery_logs')->get());
        $this->assertStringNotContainsString('Ada Obi', $dump);
        $this->assertStringNotContainsString('0803', $dump);
        $this->assertSame('http_5xx', DB::table('integration_delivery_logs')->value('error_class'));
    }

    public function test_e4_failures_back_off_1_2_4_8_16_32_60_minutes_with_jitter(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $e = $this->notice($c);
        $this->fakeHttp(['*' => Http::response('', 503)]);
        foreach ([1, 2, 4, 8, 16, 32, 60, 60] as $attempt => $minutes) {
            app(Dispatcher::class)->run();
            $e->refresh();
            $this->assertSame('failed', $e->status);
            $this->assertSame($attempt + 1, $e->attempts);
            $delay = now()->diffInSeconds($e->next_attempt_at, false);
            $this->assertEqualsWithDelta($minutes * 60, $delay, $minutes * 60 * 0.11 + 2, "attempt ".($attempt + 1));
            $this->travelTo($e->next_attempt_at->copy()->addSecond());
        }
        $this->assertSame(8, DB::table('integration_delivery_logs')->where('event_row_id', $e->id)->count(), 'One log row per attempt.');
    }

    public function test_e4_a_failed_event_is_retried_with_the_same_id_and_recovers(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $e = $this->notice($c);
        $this->fakeHttp(['*' => Http::response('', 500)]);
        app(Dispatcher::class)->run();
        $this->assertSame('failed', $e->refresh()->status);
        $this->travel(3)->minutes();
        $this->fakeHttp(['*' => $this->ackAll()]);
        app(Dispatcher::class)->run();
        $this->assertSame('acknowledged', $e->refresh()->status);
        Http::assertSent(fn (HttpRequest $r) => $r->header('Salora-Event-Id')[0] === $e->event_id);
        $this->assertSame(2, $e->attempts);
    }

    public function test_e4_a_2xx_without_an_acknowledgement_or_with_a_failed_one_is_not_success(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $e = $this->notice($c);
        $this->fakeHttp(['*' => Http::response('OK', 200)]);
        app(Dispatcher::class)->run();
        $this->assertSame('failed', $e->refresh()->status);
        $this->assertSame('no_ack', $e->last_error);
        $this->travel(3)->minutes();
        $this->fakeHttp(['*' => fn (HttpRequest $r) => Http::response(['acks' => [['event_id' => $r->header('Salora-Event-Id')[0], 'result' => 'failed', 'error_code' => 'scheduler_down']]], 200)]);
        app(Dispatcher::class)->run();
        $this->assertSame('scheduler_down', $e->refresh()->last_error);
        $this->assertSame('failed', $e->status);
    }

    public function test_e4_redirects_are_not_followed(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $e = $this->notice($c);
        $this->fakeHttp(['hms.stmarys.com.ng/*' => Http::response('', 302, ['Location' => 'https://internal.example/steal']), '*' => Http::response('NO', 200)]);
        app(Dispatcher::class)->run();
        $this->assertSame('http_3xx', $e->refresh()->last_error);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'internal.example'));
    }

    public function test_e4_duplicate_delivery_is_safe_for_the_receiver_and_the_hub(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $e = $this->notice($c);
        $this->fakeHttp(['*' => $this->ackAll()]);
        app(Dispatcher::class)->run();
        // The same event is delivered again (e.g. a replayed or retried request): the hub acknowledges it again without reprocessing.
        $this->assertSame('duplicate', app(EventStreams::class)->acknowledge($c, $e->event_id, 'received'));
        $this->assertSame(1, IntegrationEvent::query()->where('connection_id', $c->id)->count());
        // And on the receiving side, the inbox turns a second arrival of the same event id into a no-op.
        $inbox = app(EventInbox::class);
        $this->assertFalse($inbox->record($c, $e->event_id, $e->type, $e->payload)['duplicate']);
        $this->assertTrue($inbox->record($c, $e->event_id, $e->type, $e->payload)['duplicate']);
    }

    public function test_e4_events_stay_in_order_when_an_earlier_one_fails(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $first = $this->notice($c, 'first');
        $second = $this->notice($c, 'second');
        $this->fakeHttp(['*' => Http::response('', 500)]);
        $stats = app(Dispatcher::class)->run();
        $this->assertSame(1, $stats['attempted'], 'The second is not tried ahead of the first.');
        $this->assertSame('pending', $second->refresh()->status);
        $this->assertSame(1, $first->refresh()->attempts);
    }

    public function test_e4_a_connection_that_is_suspended_receives_nothing(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $this->notice($c);
        app(ConnectionRegistry::class)->suspend($c, 'Suspended for the test');
        $this->fakeHttp(['*' => $this->ackAll()]);
        $this->assertSame(0, app(Dispatcher::class)->run()['attempted']);
        Http::assertNothingSent();
        app(ConnectionRegistry::class)->reinstate($c->refresh());
        $this->assertSame(1, app(Dispatcher::class)->run()['delivered'], 'After reinstatement the waiting event is delivered.');
    }

    public function test_e4_a_webhook_subscription_filters_event_types(): void
    {
        [$c] = $this->makeConnection($this->orgA, 'push_webhook');
        app(ConnectionRegistry::class)->registerWebhook($c, 'https://hms.stmarys.com.ng/hooks', ['booking.requested']);
        $e = $this->notice($c);                                                  // platform.notice is not subscribed
        $this->fakeHttp(['*' => Http::response('', 500)]);
        app(Dispatcher::class)->run();
        Http::assertNothingSent();
        $this->assertSame('acknowledged', $e->refresh()->status, 'Not subscribed: nothing to deliver, so it does not pile up.');
    }

    public function test_e4_during_rotation_both_secrets_sign_the_request(): void
    {
        [$c, $old] = $this->pushConnection($this->orgA);
        $new = app(ConnectionRegistry::class)->rotateWebhookSecret($c);
        $this->notice($c);
        $this->fakeHttp(['*' => $this->ackAll()]);
        app(Dispatcher::class)->run();
        Http::assertSent(function (HttpRequest $r) use ($old, $new) {
            $h = $r->header('Salora-Signature')[0];
            $this->assertSame(2, substr_count($h, 'v1='));
            (new WebhookSigner)->verify($h, $r->body(), [$old]);
            (new WebhookSigner)->verify($h, $r->body(), [$new]);

            return true;
        });
    }

    public function test_e4_no_webhook_registered_is_a_failed_attempt_not_a_crash(): void
    {
        [$c] = $this->makeConnection($this->orgA, 'push_webhook');
        $e = $this->notice($c);
        $this->fakeHttp([]);
        app(Dispatcher::class)->run();
        $this->assertSame('no_webhook', $e->refresh()->last_error);
    }

    // ---------------------------------------------------------------- dead letter

    public function test_e5_after_24_hours_an_undelivered_event_is_dead_lettered_into_a_conflict_and_can_be_retried(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $e = $this->notice($c, 'never delivered');
        $this->fakeHttp(['*' => Http::response('', 500)]);
        app(Dispatcher::class)->run();
        $this->travel(25)->hours();
        $stats = app(Dispatcher::class)->run();
        $this->assertGreaterThanOrEqual(1, $stats['dead']);
        $e->refresh();
        $this->assertSame('dead', $e->status);
        $conflict = IntegrationConflict::query()->where('event_row_id', $e->id)->firstOrFail();
        $this->assertSame('dead_letter', $conflict->kind);
        $this->assertSame('open', $conflict->status);
        $this->assertStringNotContainsString('never delivered', json_encode($conflict->toArray()), 'A conflict summary holds no payload.');
        app(Dispatcher::class)->run();
        $this->assertSame(1, IntegrationConflict::query()->where('event_row_id', $e->id)->count(), 'Dead-lettered once, not on every run.');
    }

    public function test_e5_a_pull_connector_that_never_returns_also_dead_letters_its_events(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        $e = $this->notice($c);
        $this->travel(25)->hours();
        $this->assertSame(1, app(EventStreams::class)->sweepExpired());
        $this->assertSame('dead', $e->refresh()->status);
    }

    public function test_e5_a_hospital_administrator_can_resolve_a_conflict_and_ask_for_a_retry(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $e = $this->notice($c);
        $this->fakeHttp(['*' => Http::response('', 500)]);
        app(Dispatcher::class)->run();
        $this->travel(25)->hours();
        app(Dispatcher::class)->run();
        $conflict = IntegrationConflict::query()->where('event_row_id', $e->id)->firstOrFail();

        $admin = $this->member($this->orgA, 'Hospital Administrator');
        $this->actingAsMember($admin, $this->orgA)->getJson('/api/v1/integrations/conflicts')->assertOk()->assertJsonPath('data.0.id', $conflict->id);
        $other = $this->member($this->orgB, 'Hospital Administrator');
        $this->actingAsMember($other, $this->orgB)->postJson("/api/v1/integrations/conflicts/{$conflict->id}/resolve", ['resolution_note' => 'not mine'])->assertNotFound();
        $this->actingAsMember($admin, $this->orgA)->postJson("/api/v1/integrations/conflicts/{$conflict->id}/resolve", ['resolution_note' => 'Receiver was down; trying again', 'retry' => true])->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->assertSame('pending', $e->refresh()->status);
        $this->fakeHttp(['*' => $this->ackAll()]);
        $this->assertSame(1, app(Dispatcher::class)->run()['delivered']);
        $this->assertSame('acknowledged', $e->refresh()->status);
    }

    // ---------------------------------------------------------------- in-process transport

    public function test_e6_the_in_process_transport_hands_the_same_envelope_to_a_registered_handler(): void
    {
        [$c] = $this->makeConnection($this->orgA, 'in_process');
        $got = [];
        app(InProcessTransport::class)->register($this->orgA->id, function (array $envelope) use (&$got) {
            $got[] = $envelope;

            return ['result' => 'processed'];
        });
        $e = $this->notice($c, 'in process');
        $this->assertSame(1, app(Dispatcher::class)->run()['delivered']);
        $this->assertSame($e->event_id, $got[0]['event_id']);
        $this->assertSame('in process', $got[0]['data']['message']);
        $this->assertSame('acknowledged', $e->refresh()->status);
        $this->assertNotNull($e->processed_at);
        $log = DB::table('integration_delivery_logs')->where('event_row_id', $e->id)->first();
        $this->assertSame('in_process', $log->transport);
    }

    public function test_e6_a_failing_or_missing_handler_is_retried_like_any_other_failure(): void
    {
        [$c] = $this->makeConnection($this->orgA, 'in_process');
        $e = $this->notice($c);
        app(Dispatcher::class)->run();
        $this->assertSame('no_receiver', $e->refresh()->last_error);
        app(InProcessTransport::class)->register($this->orgA->id, fn () => throw new \RuntimeException('boom'));
        $this->travel(3)->minutes();
        app(Dispatcher::class)->run();
        $this->assertSame('runtime_exception', $e->refresh()->last_error);
        app(InProcessTransport::class)->register($this->orgA->id, fn () => ['result' => 'failed', 'error_code' => 'busy']);
        $this->travel(5)->minutes();
        app(Dispatcher::class)->run();
        $this->assertSame('busy', $e->refresh()->last_error);
        app(InProcessTransport::class)->register($this->orgA->id, fn () => ['result' => 'received']);
        $this->travel(10)->minutes();
        $this->assertSame(1, app(Dispatcher::class)->run()['delivered']);
    }

    public function test_e7_conformance_every_transport_delivers_the_same_envelope(): void
    {
        $seen = [];

        [$inproc] = $this->makeConnection($this->orgA, 'in_process');
        app(InProcessTransport::class)->register($this->orgA->id, function (array $env) use (&$seen) {
            $seen['in_process'] = $env;

            return ['result' => 'processed'];
        });
        $this->notice($inproc, 'same');

        [$push] = $this->pushConnection($this->orgB);
        $this->notice($push, 'same');
        $this->fakeHttp(['*' => function (HttpRequest $r) use (&$seen) {
            $seen['push'] = json_decode($r->body(), true);

            return Http::response(['acks' => [['event_id' => $seen['push']['event_id'], 'result' => 'processed']]], 200);
        }]);
        app(Dispatcher::class)->run();

        $orgC = $this->makeOrg('Org C', 'professional');
        [$pull, $secret] = $this->makeConnection($orgC);
        $this->notice($pull, 'same');
        $seen['pull'] = $this->pull($this->tokenFor($pull, $secret))->json('events.0');

        foreach (['in_process', 'push', 'pull'] as $transport) {
            $this->assertSame(['data', 'event_id', 'occurred_at', 'schema_version', 'sequence', 'type'], $this->sortedKeys($seen[$transport]), $transport);
            $this->assertSame('platform.notice', $seen[$transport]['type']);
            $this->assertSame(1, $seen[$transport]['schema_version']);
            $this->assertSame(['message' => 'same', 'severity' => 'info'], $seen[$transport]['data']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $seen[$transport]['occurred_at']);
        }
    }

    private function sortedKeys(array $a): array
    {
        $k = array_keys($a);
        sort($k);

        return $k;
    }

    // ---------------------------------------------------------------- health

    public function test_e8_silence_makes_a_connection_degraded_after_5_minutes_and_offline_after_15(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $this->asClient($this->tokenFor($c, $secret), $this->idem())->postJson('/integration/v1/heartbeat', ['software_version' => '1.8.2', 'queue_depth' => 2])->assertOk();
        $monitor = app(HealthMonitor::class);
        $this->travel(4)->minutes();
        $this->assertSame(0, $monitor->sweep());
        $this->travel(2)->minutes();
        $this->assertSame(1, $monitor->sweep());
        $this->assertSame('degraded', $c->refresh()->status);
        $this->travel(10)->minutes();
        $monitor->sweep();
        $this->assertSame('offline', $c->refresh()->status);
        $this->assertSame(0, $monitor->sweep(), 'No change, no churn.');
        $this->assertSame('1.8.2', $c->software_version);
    }

    public function test_e8_a_heartbeat_restores_the_connection_and_leaves_suspension_alone(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $t = $this->tokenFor($c, $secret);
        $c->forceFill(['status' => 'offline'])->save();
        $this->asClient($t, $this->idem())->postJson('/integration/v1/heartbeat', ['queue_depth' => 0])->assertOk()->assertJsonPath('status', 'active');
        app(ConnectionRegistry::class)->suspend($c->refresh(), 'Suspended for the test');
        $this->travel(30)->minutes();
        $this->assertSame(0, app(HealthMonitor::class)->sweep());
        $this->assertSame('suspended', $c->refresh()->status);
    }

    public function test_e8_in_process_connections_are_never_degraded_by_silence(): void
    {
        [$c] = $this->makeConnection($this->orgA, 'in_process');
        $this->travel(2)->hours();
        $this->assertSame(0, app(HealthMonitor::class)->sweep());
        $this->assertSame('active', $c->refresh()->status);
    }

    // ---------------------------------------------------------------- the scheduled commands

    public function test_the_upkeep_commands_dispatch_events_and_apply_the_health_rule(): void
    {
        [$c] = $this->pushConnection($this->orgA);
        $e = $this->notice($c);
        $this->fakeHttp(['*' => $this->ackAll()]);
        $this->assertSame(0, Artisan::call('integration:upkeep', ['task' => 'dispatch']));
        $this->assertSame('acknowledged', $e->refresh()->status);
        $this->travel(20)->minutes();
        $this->assertSame(0, Artisan::call('integration:upkeep', ['task' => 'monitor']));
        $this->assertSame('offline', $c->refresh()->status);
        $this->assertSame(1, Artisan::call('integration:upkeep', ['task' => 'nonsense']));
    }

    // ---------------------------------------------------------------- admin API

    public function test_the_platform_creates_a_connection_and_the_secret_is_shown_once(): void
    {
        $this->actingAsMember($this->platformUser('platform_admin'));
        $res = $this->postJson('/api/v1/platform/integrations/connections', ['organization_id' => $this->orgA->id, 'transport' => 'pull_connector', 'scopes' => ['events:read', 'health:write']])->assertCreated();
        $secret = $res->json('client_secret');
        $this->assertStringStartsWith('scs_', $secret);
        $list = $this->getJson('/api/v1/platform/integrations/connections')->assertOk();
        $this->assertStringNotContainsString($secret, $list->getContent());
        $this->assertStringNotContainsString(hash('sha256', $secret), $list->getContent());
        $this->assertSame('salora_', substr($list->json('data.0.client_id'), 0, 7));
        $this->postJson('/api/v1/platform/integrations/connections', ['organization_id' => $this->orgA->id, 'transport' => 'pull_connector', 'scopes' => ['events:read']])->assertStatus(409)->assertJsonPath('error.code', 'connection_exists');
        $this->postJson('/api/v1/platform/integrations/connections', ['organization_id' => $this->orgB->id, 'transport' => 'pull_connector', 'scopes' => ['root:everything']])->assertStatus(422)->assertJsonPath('error.code', 'invalid_scope');
        $this->tokenResponse(IntegrationConnection::query()->where('organization_id', $this->orgA->id)->firstOrFail(), $secret)->assertOk();
    }

    public function test_the_platform_can_change_scopes_suspend_reinstate_and_revoke(): void
    {
        [$c, $secret] = $this->makeConnection($this->orgA);
        $this->actingAsMember($this->platformUser('platform_admin'));
        $this->putJson("/api/v1/platform/integrations/connections/{$c->id}/scopes", ['scopes' => ['health:write']])->assertOk()->assertJsonPath('data.scopes.0', 'health:write');
        $this->postJson("/api/v1/platform/integrations/connections/{$c->id}/suspend", ['reason' => 'Misbehaving client'])->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->postJson("/api/v1/platform/integrations/connections/{$c->id}/suspend", ['reason' => 'Again again'])->assertStatus(409);
        $this->postJson("/api/v1/platform/integrations/connections/{$c->id}/reinstate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson("/api/v1/platform/integrations/connections/{$c->id}/revoke")->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->tokenResponse($c, $secret)->assertStatus(401);
        $this->assertSame(0, \App\Modules\Integration\Models\IntegrationCredential::query()->where('connection_id', $c->id)->whereIn('status', ['active', 'next'])->count());
    }

    public function test_only_platform_staff_with_the_permission_can_manage_connections(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        $this->actingAsMember($this->member($this->orgA, 'Hospital Administrator'), $this->orgA);
        $this->getJson('/api/v1/platform/integrations/connections')->assertForbidden();
        $this->actingAsMember($this->platformUser('support_admin'));
        $this->getJson('/api/v1/platform/integrations/connections')->assertForbidden();
        $this->postJson("/api/v1/platform/integrations/connections/{$c->id}/revoke")->assertForbidden();
        $this->actingAsMember($this->platformUser('integration_admin'));
        $this->getJson('/api/v1/platform/integrations/connections')->assertOk();
    }

    public function test_a_hospital_sees_only_its_own_connection_without_secrets(): void
    {
        [$ca, $sa] = $this->makeConnection($this->orgA);
        [$cb] = $this->makeConnection($this->orgB);
        $admin = $this->member($this->orgA, 'Hospital Administrator');
        $res = $this->actingAsMember($admin, $this->orgA)->getJson('/api/v1/integrations/connections')->assertOk();
        $this->assertSame([$ca->id], array_column($res->json('data'), 'id'));
        $this->assertStringNotContainsString($sa, $res->getContent());
        $this->assertStringNotContainsString('secret_hash', $res->getContent());
        $this->getJson("/api/v1/integrations/connections/{$cb->id}/events")->assertNotFound();
        $this->postJson("/api/v1/integrations/connections/{$cb->id}/credentials/rotate")->assertNotFound();
        $this->putJson("/api/v1/integrations/connections/{$cb->id}/webhook", ['url' => 'https://hms.example.com/h'])->assertNotFound();
    }

    public function test_a_clerk_cannot_see_or_change_integrations(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        $this->actingAsMember($this->member($this->orgA, 'Receptionist'), $this->orgA);
        $this->getJson('/api/v1/integrations/connections')->assertForbidden();
        $this->postJson("/api/v1/integrations/connections/{$c->id}/credentials/rotate")->assertForbidden();
    }

    public function test_the_hospital_rotates_its_credential_and_both_work_until_the_old_one_is_retired(): void
    {
        [$c, $old] = $this->makeConnection($this->orgA);
        $admin = $this->member($this->orgA, 'Hospital Administrator');
        $this->actingAsMember($admin, $this->orgA);
        $new = $this->postJson("/api/v1/integrations/connections/{$c->id}/credentials/rotate")->assertCreated();
        $this->tokenResponse($c, $old)->assertOk();
        $this->tokenResponse($c, $new->json('client_secret'))->assertOk();
        $oldKey = \App\Modules\Integration\Models\IntegrationCredential::query()->where('connection_id', $c->id)->where('status', 'active')->value('key_id');
        $this->postJson("/api/v1/integrations/connections/{$c->id}/credentials/{$oldKey}/retire")->assertOk()->assertJsonPath('data.status', 'retired');
        $this->tokenResponse($c, $old)->assertStatus(401);
        $this->tokenResponse($c, $new->json('client_secret'))->assertOk();
    }

    public function test_webhook_registration_accepts_only_safe_public_https_addresses(): void
    {
        [$c] = $this->makeConnection($this->orgA, 'push_webhook');
        $admin = $this->member($this->orgA, 'Hospital Administrator');
        $this->actingAsMember($admin, $this->orgA);
        foreach (['http://hms.stmarys.com.ng/hooks', 'https://127.0.0.1/hooks', 'https://169.254.169.254/latest', 'https://localhost/hooks', 'https://intranet.internal/hooks', 'https://hms.stmarys.com.ng:8443/hooks',
            'https://user:pass@hms.stmarys.com.ng/hooks', 'ftp://hms.stmarys.com.ng/x', 'not a url'] as $bad) {
            $this->putJson("/api/v1/integrations/connections/{$c->id}/webhook", ['url' => $bad])->assertStatus(422);
        }
        $this->putJson("/api/v1/integrations/connections/{$c->id}/webhook", ['url' => 'https://hms.stmarys.com.ng/hooks', 'event_types' => ['made.up']])->assertStatus(422);
        $first = $this->putJson("/api/v1/integrations/connections/{$c->id}/webhook", ['url' => 'https://HMS.StMarys.com.ng/hooks', 'event_types' => ['booking.requested']])->assertCreated();
        $this->assertStringStartsWith('whsec_', $first->json('signing_secret'));
        $this->assertSame('https://hms.stmarys.com.ng/hooks', $first->json('data.webhook.url'));
        $second = $this->putJson("/api/v1/integrations/connections/{$c->id}/webhook", ['url' => 'https://hms.stmarys.com.ng/v2/hooks'])->assertOk();
        $this->assertNull($second->json('signing_secret'), 'The secret is shown once, at creation.');
        $this->assertStringNotContainsString($first->json('signing_secret'), $this->getJson('/api/v1/integrations/connections')->getContent());
    }

    public function test_admin_event_views_show_metadata_but_never_payloads(): void
    {
        [$c] = $this->makeConnection($this->orgA);
        $this->notice($c, 'Visitor Ada Obi, 0803 000 0000');
        $admin = $this->member($this->orgA, 'Hospital Administrator');
        $res = $this->actingAsMember($admin, $this->orgA)->getJson("/api/v1/integrations/connections/{$c->id}/events")->assertOk();
        $this->assertSame('platform.notice', $res->json('data.0.type'));
        $this->assertStringNotContainsString('Ada Obi', $res->getContent());
        $this->assertArrayNotHasKey('payload', $res->json('data.0'));
    }
}
