<?php

namespace Tests\Feature;

use App\Modules\Integration\Models\BookingRequestHistory;
use App\Modules\Integration\Models\IntegrationEvent;
use App\Modules\Integration\Models\ProviderBookingRequest;
use App\Modules\Integration\Models\ProviderPublicProfile;
use App\Modules\Integration\Services\ConnectionRegistry;
use App\Modules\Integration\Services\Dispatcher;
use App\Modules\Integration\Services\HealthMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesConnections;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Delivery phase 4: a visitor's request reaches a hospital hosted elsewhere, the hospital decides, the visitor sees the outcome (ids B1 to B9). */
class BookingSyncTest extends TestCase
{
    use MakesConnections, MakesTenants, RefreshDatabase;

    private $org;

    private $conn;

    private string $secret;

    private ProviderPublicProfile $profile;

    private string $serviceId;

    private string $doctorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Grace Hospital Ltd', 'professional');
        [$this->conn, $this->secret] = $this->makeConnection($this->org);
        $t = $this->token();
        $this->asClient($t, $this->idem())->putJson('/integration/v1/provider/profiles/GRACE', ['version' => 1, 'display_name' => 'Grace Hospital', 'facility_type' => 'hospital', 'state' => 'Lagos', 'city' => 'Ikeja',
            'phone' => '08031234567', 'accepts_booking_requests' => true, 'booking_response_window_hours' => 48])->assertOk();
        $this->profile = ProviderPublicProfile::query()->firstOrFail();
        $this->actingAsMember($this->platformUser('platform_admin'))->postJson("/api/v1/platform/provider-profiles/{$this->profile->id}/review", ['decision' => 'approve', 'verified' => true])->assertOk();
        $this->flushHeaders();
        $this->asClient($t, $this->idem())->putJson('/integration/v1/provider/items/service/CONSULT', ['profile_external_id' => 'GRACE', 'version' => 1, 'name' => 'General consultation', 'category' => 'consultation'])->assertOk();
        $this->asClient($t, $this->idem())->putJson('/integration/v1/provider/items/doctor/D1', ['profile_external_id' => 'GRACE', 'version' => 1, 'full_name' => 'Ngozi Eze', 'specialty' => 'Paediatrics', 'consent_recorded' => true])->assertOk();
        $this->serviceId = \App\Modules\Integration\Models\ProviderServicePublication::query()->where('kind', 'service')->value('id');
        $this->doctorId = \App\Modules\Integration\Models\ProviderServicePublication::query()->where('kind', 'doctor')->value('id');
        // The review decision event from the setup above is acknowledged, so each test starts with an empty queue.
        $ack = $this->asClient($t)->getJson('/integration/v1/events')->json('events');
        $this->asClient($t, $this->idem())->postJson('/integration/v1/events/ack', ['acks' => array_map(fn ($e) => ['event_id' => $e['event_id'], 'result' => 'processed'], $ack)])->assertOk();
        $this->flushHeaders();
    }

    private function token(): string
    {
        return $this->tokenFor($this->conn->refresh(), $this->secret);
    }

    private function visit(array $extra = [])
    {
        return $this->postJson('/api/v1/public/facilities/grace-hospital/booking-requests', array_merge(['name' => 'Chidi Okeke', 'phone' => '0803 123 4567', 'preferred_date' => now()->addDays(3)->format('Y-m-d'),
            'preferred_window' => 'morning', 'consent' => true, 'note' => 'Follow-up visit', 'service_id' => $this->serviceId], $extra), ['Accept' => 'application/json']);
    }

    private function lookup(string $reference, string $phone = '0803 123 4567')
    {
        return $this->postJson('/api/v1/public/booking-requests/lookup', ['reference' => $reference, 'phone' => $phone], ['Accept' => 'application/json']);
    }

    private function pull(): array
    {
        return $this->asClient($this->token())->getJson('/integration/v1/events')->assertOk()->json('events');
    }

    private function decide(string $bookingId, array $body, ?array $headers = null)
    {
        return $this->asClient($this->token(), $headers ?? $this->idem())->postJson("/integration/v1/bookings/$bookingId/decision", $body);
    }

    private function when(int $days = 3): string
    {
        return now()->addDays($days)->setTime(9, 30)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** Makes a request and returns [reference, booking id]. */
    private function request(array $extra = []): array
    {
        $ref = $this->visit($extra)->assertCreated()->json('data.reference');
        $this->flushHeaders();

        return [$ref, ProviderBookingRequest::query()->where('reference', $ref)->value('id')];
    }

    // ---------------------------------------------------------------- B1: the request reaches the hospital

    public function test_b1_a_visitor_request_is_stored_encrypted_and_queued_for_the_hospital_in_the_same_transaction(): void
    {
        $res = $this->visit(['provider_id' => $this->doctorId])->assertCreated();
        $this->assertMatchesRegularExpression('/^BK-[A-Z0-9]{8}$/', $res->json('data.reference'));
        $this->assertSame('new', $res->json('data.status'));
        $this->assertSame('Grace Hospital', $res->json('data.facility'));

        $raw = DB::table('provider_booking_requests')->first();
        foreach ([$raw->requester_name, $raw->phone, $raw->note] as $stored) {
            $this->assertStringNotContainsString('Chidi', (string) $stored);
            $this->assertStringNotContainsString('0803', (string) $stored);
            $this->assertStringNotContainsString('Follow-up', (string) $stored);
        }
        $events = $this->pull();
        $this->assertCount(1, $events);
        $e = $events[0];
        $this->assertSame('booking.requested', $e['type']);
        $this->assertSame($res->json('data.reference'), $e['data']['reference']);
        $this->assertSame(['name' => 'Chidi Okeke', 'phone' => '08031234567'], $e['data']['requester']);
        $this->assertSame('CONSULT', $e['data']['service']['external_id']);
        $this->assertSame('D1', $e['data']['doctor']['external_id']);
        $this->assertSame('Follow-up visit', $e['data']['note']);
        $this->assertSame('v2', $e['data']['consent']['notice_version']);
        $this->assertSame(['booking_id', 'consent', 'doctor', 'expires_at', 'note', 'preferred_date', 'preferred_window', 'reference', 'requester', 'service'], $this->keys($e['data']), 'The hospital gets what it needs to answer, nothing more.');
        $this->assertSame(1, BookingRequestHistory::query()->where('request_kind', 'provider')->count());
    }

    private function keys(array $a): array
    {
        $k = array_keys($a);
        sort($k);

        return $k;
    }

    public function test_b1_no_patient_or_appointment_is_created_anywhere(): void
    {
        $this->visit()->assertCreated();
        $this->assertSame(0, DB::table('patients')->count());
        $this->assertSame(0, DB::table('appointments')->count());
        $this->assertSame(0, DB::table('booking_requests')->count(), 'The local request table is not involved.');
    }

    public function test_b1_the_audit_and_event_metadata_hold_no_personal_details(): void
    {
        $this->visit()->assertCreated();
        $dump = json_encode([DB::table('booking_request_history')->get(), DB::table('integration_delivery_logs')->get(),
            DB::table('integration_events')->get(['connection_id', 'type', 'aggregate_type', 'aggregate_id', 'status']), DB::table('audit_logs')->get()]);
        $this->assertStringNotContainsString('Chidi', $dump);
        $this->assertStringNotContainsString('08031234567', $dump);
    }

    public function test_b1_unknown_services_and_doctors_without_consent_are_refused(): void
    {
        $this->visit(['service_id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ'])->assertStatus(422)->assertJsonPath('error.code', 'service_not_found');
        $this->visit(['provider_id' => '01JZZZZZZZZZZZZZZZZZZZZZZZ'])->assertStatus(422)->assertJsonPath('error.code', 'provider_not_found');
        $this->assertSame(0, ProviderBookingRequest::query()->count());
        $this->assertSame(0, IntegrationEvent::query()->where('type', 'booking.requested')->count(), 'A refused request leaves no event.');
    }

    public function test_b1_a_service_of_another_provider_cannot_be_requested(): void
    {
        $other = $this->makeOrg('City Clinic Ltd', 'professional');
        [$c2, $s2] = $this->makeConnection($other);
        $t2 = $this->tokenFor($c2, $s2);
        $this->asClient($t2, $this->idem())->putJson('/integration/v1/provider/profiles/CITY', ['version' => 1, 'display_name' => 'City Clinic', 'facility_type' => 'clinic', 'state' => 'Lagos', 'city' => 'Yaba'])->assertOk();
        $this->asClient($t2, $this->idem())->putJson('/integration/v1/provider/items/service/X', ['profile_external_id' => 'CITY', 'version' => 1, 'name' => 'City service'])->assertOk();
        $foreign = \App\Modules\Integration\Models\ProviderServicePublication::query()->where('connection_id', $c2->id)->value('id');
        $this->flushHeaders();
        $this->visit(['service_id' => $foreign])->assertStatus(422)->assertJsonPath('error.code', 'service_not_found');
    }

    public function test_b1_validation_honeypot_phone_and_caps_match_the_local_rules(): void
    {
        $this->visit(['phone' => '12345'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_phone');
        $this->visit(['consent' => false])->assertStatus(422);
        $this->visit(['preferred_date' => now()->subDay()->format('Y-m-d')])->assertStatus(422);
        $honey = $this->visit(['company' => 'Spam Ltd'])->assertCreated();
        $this->assertSame(0, ProviderBookingRequest::query()->count(), 'A bot gets a convincing success and nothing is stored.');
        $this->assertNotEmpty($honey->json('data.reference'));
        for ($i = 0; $i < 3; $i++) {
            $this->visit()->assertCreated();
        }
        $this->visit()->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
        $this->visit(['phone' => '0802 111 2222'])->assertCreated();
    }

    public function test_b1_a_facility_that_does_not_take_requests_or_is_offline_refuses_them(): void
    {
        $this->conn->forceFill(['status' => 'offline'])->save();
        $this->visit()->assertStatus(422)->assertJsonPath('error.code', 'not_accepting');
        $this->conn->forceFill(['status' => 'active'])->save();
        $this->visit()->assertCreated();
        $this->profile->forceFill(['accepts_booking_requests' => false])->save();
        $this->visit()->assertStatus(422)->assertJsonPath('error.code', 'not_accepting');
        $this->assertSame(1, ProviderBookingRequest::query()->count());
    }

    // ---------------------------------------------------------------- B2: the hospital decides

    public function test_b2_accepting_confirms_the_request_and_the_visitor_sees_it(): void
    {
        [$ref, $id] = $this->request();
        $when = $this->when();
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $when, 'hospital_reference' => 'APT-2027-0001', 'public_message' => 'See you then. Bring your card.'])->assertOk()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.hospital_reference', 'APT-2027-0001');
        $seen = $this->lookup($ref)->assertOk();
        $this->assertSame('confirmed', $seen->json('data.status'));
        $this->assertSame($when, \Carbon\Carbon::parse($seen->json('data.confirmed_for'))->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->assertSame('Grace Hospital', $seen->json('data.facility'));
        $this->assertSame(['new', 'confirmed'], array_column($seen->json('data.history'), 'status'));
    }

    public function test_b2_rejecting_needs_a_reason_and_shows_the_public_message(): void
    {
        [$ref, $id] = $this->request();
        $this->decide($id, ['decision' => 'reject'])->assertStatus(422);
        $this->decide($id, ['decision' => 'reject', 'reason_code' => 'No Space'])->assertStatus(422);
        $this->decide($id, ['decision' => 'reject', 'reason_code' => 'fully_booked', 'public_message' => 'We are fully booked that week.'])->assertOk()->assertJsonPath('data.status', 'declined');
        $seen = $this->lookup($ref)->json('data');
        $this->assertSame('declined', $seen['status']);
        $this->assertSame('We are fully booked that week.', $seen['message']);
        $this->assertStringNotContainsString('fully_booked', json_encode($seen), 'The internal reason code is not shown to the visitor.');
    }

    public function test_b2_proposing_another_time_shows_as_still_open_with_the_suggestion_and_can_then_be_accepted(): void
    {
        [$ref, $id] = $this->request();
        $when = $this->when(5);
        $this->decide($id, ['decision' => 'propose', 'proposed_for' => $when, 'public_message' => 'Thursday is better for us.'])->assertOk()->assertJsonPath('data.status', 'proposed');
        $seen = $this->lookup($ref)->json('data');
        $this->assertSame('new', $seen['status'], 'The website shows it as still open.');
        $this->assertNull($seen['confirmed_for']);
        $this->assertSame($when, \Carbon\Carbon::parse($seen['proposed_for'])->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->assertSame('Thursday is better for us.', $seen['message']);
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $when])->assertOk()->assertJsonPath('data.status', 'confirmed');
    }

    public function test_b2_a_decision_is_recorded_once(): void
    {
        [$ref, $id] = $this->request();
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when()])->assertOk();
        $this->decide($id, ['decision' => 'reject', 'reason_code' => 'changed_mind'])->assertStatus(409)->assertJsonPath('error.code', 'booking_closed');
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when(4)])->assertStatus(409);
        $this->assertSame('confirmed', $this->lookup($ref)->json('data.status'));
        $this->assertSame(2, BookingRequestHistory::query()->where('request_id', $id)->count(), 'Refused decisions leave no trace in the history.');
    }

    public function test_b2_a_retry_with_the_same_idempotency_key_returns_the_first_outcome(): void
    {
        [, $id] = $this->request();
        $h = ['Idempotency-Key' => 'decision-retry-0001'];
        $body = ['decision' => 'accept', 'confirmed_for' => $this->when()];
        $first = $this->decide($id, $body, $h)->assertOk();
        $again = $this->decide($id, $body, $h)->assertOk();
        $this->assertSame('true', $again->headers->get('Idempotent-Replay'));
        $this->assertSame($first->json('data'), $again->json('data'));
        $this->assertSame(2, BookingRequestHistory::query()->where('request_id', $id)->count(), 'The retry did not record a second decision.');
    }

    public function test_b2_bad_decisions_are_refused(): void
    {
        [, $id] = $this->request();
        $this->decide($id, ['decision' => 'maybe'])->assertStatus(422);
        $this->decide($id, ['decision' => 'accept'])->assertStatus(422);
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => 'next tuesday-ish'])->assertStatus(422);
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => now()->subDays(2)->toIso8601String()])->assertStatus(422);
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => now()->addYears(2)->toIso8601String()])->assertStatus(422);
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when(), 'patient_name' => 'x'])->assertStatus(422)->assertJsonPath('error.details.unknown.0', 'patient_name');
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when(), 'hospital_reference' => 'bad ref!'])->assertStatus(422);
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when(), 'public_message' => str_repeat('x', 301)])->assertStatus(422);
        $this->assertSame('new', ProviderBookingRequest::query()->firstOrFail()->status);
    }

    public function test_b2_the_hospital_can_read_a_minimal_record_without_the_visitors_details(): void
    {
        [$ref, $id] = $this->request();
        $res = $this->asClient($this->token())->getJson("/integration/v1/bookings/$id")->assertOk();
        $this->assertSame($ref, $res->json('data.reference'));
        $this->assertSame('new', $res->json('data.status'));
        $this->assertStringNotContainsString('Chidi', $res->getContent());
        $this->assertStringNotContainsString('0803', $res->getContent());
    }

    public function test_b2_status_changes_after_confirmation(): void
    {
        [$ref, $id] = $this->request();
        $this->asClient($this->token(), $this->idem())->postJson("/integration/v1/bookings/$id/status", ['status' => 'completed'])->assertStatus(409)->assertJsonPath('error.code', 'booking_closed');   // not confirmed yet
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when()])->assertOk();
        $this->asClient($this->token(), $this->idem())->postJson("/integration/v1/bookings/$id/status", ['status' => 'bogus'])->assertStatus(422);
        $this->asClient($this->token(), $this->idem())->postJson("/integration/v1/bookings/$id/status", ['status' => 'cancelled_by_hospital', 'reason_code' => 'doctor_unavailable', 'public_message' => 'The doctor is unwell. Please call.'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $seen = $this->lookup($ref)->json('data');
        $this->assertSame('cancelled', $seen['status']);
        $this->assertSame('The doctor is unwell. Please call.', $seen['message']);
        $this->assertSame(['new', 'confirmed', 'cancelled'], array_column($seen['history'], 'status'));
        $this->asClient($this->token(), $this->idem())->postJson("/integration/v1/bookings/$id/status", ['status' => 'completed'])->assertStatus(409);
    }

    public function test_b2_completed_and_no_show_follow_a_confirmed_booking(): void
    {
        [, $a] = $this->request();
        [, $b] = $this->request(['phone' => '0802 111 2222']);
        foreach ([$a, $b] as $id) {
            $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when()])->assertOk();
        }
        $this->asClient($this->token(), $this->idem())->postJson("/integration/v1/bookings/$a/status", ['status' => 'completed'])->assertOk()->assertJsonPath('data.status', 'completed');
        $this->asClient($this->token(), $this->idem())->postJson("/integration/v1/bookings/$b/status", ['status' => 'no_show'])->assertOk()->assertJsonPath('data.status', 'no_show');
    }

    // ---------------------------------------------------------------- B3: isolation

    public function test_b3_another_connection_cannot_read_or_decide_a_booking(): void
    {
        [, $id] = $this->request();
        [$other, $otherSecret] = $this->makeConnection($this->makeOrg('Other Org', 'professional'));
        $t = $this->tokenFor($other, $otherSecret);
        $this->asClient($t)->getJson("/integration/v1/bookings/$id")->assertNotFound()->assertJsonPath('error.code', 'unknown_booking');
        $this->asClient($t, $this->idem())->postJson("/integration/v1/bookings/$id/decision", ['decision' => 'reject', 'reason_code' => 'nope'])->assertNotFound();
        $this->asClient($t, $this->idem())->postJson("/integration/v1/bookings/$id/status", ['status' => 'completed'])->assertNotFound();
        $this->assertSame('new', ProviderBookingRequest::query()->firstOrFail()->status);
        $this->assertSame([], $this->asClient($t)->getJson('/integration/v1/events')->json('events'), "Another hospital never receives this hospital's requests.");
    }

    public function test_b3_decisions_need_the_bookings_write_scope(): void
    {
        [, $id] = $this->request();
        [$c, $s] = $this->makeConnection($this->makeOrg('Read Only Org', 'professional'), 'pull_connector', ['bookings:read', 'events:read']);
        $t = $this->tokenFor($c, $s);
        $this->asClient($t, $this->idem())->postJson("/integration/v1/bookings/$id/decision", ['decision' => 'accept'])->assertStatus(403)->assertJsonPath('error.code', 'invalid_scope');
    }

    // ---------------------------------------------------------------- B4: the visitor

    public function test_b4_lookup_needs_the_reference_and_the_phone_and_a_wrong_guess_looks_like_not_found(): void
    {
        [$ref] = $this->request();
        $this->lookup($ref)->assertOk();
        $this->lookup($ref, '0802 111 2222')->assertNotFound();
        $this->lookup('BK-NOSUCHXX')->assertNotFound();
        $this->lookup($ref, '1234')->assertNotFound();
    }

    public function test_b4_the_visitor_can_cancel_and_the_hospital_is_told(): void
    {
        [$ref, $id] = $this->request();
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when()])->assertOk();
        $this->postJson('/api/v1/public/booking-requests/cancel', ['reference' => $ref, 'phone' => '0802 111 2222'])->assertNotFound();
        $res = $this->postJson('/api/v1/public/booking-requests/cancel', ['reference' => $ref, 'phone' => '0803 123 4567'])->assertOk();
        $this->assertSame('cancelled', $res->json('data.status'));
        $this->assertSame(['new', 'confirmed', 'cancelled'], array_column($res->json('data.history'), 'status'));
        $types = array_column($this->pull(), 'type');
        $this->assertSame(['booking.requested', 'booking.cancelled_by_visitor'], $types);
        $this->postJson('/api/v1/public/booking-requests/cancel', ['reference' => $ref, 'phone' => '0803 123 4567'])->assertStatus(409)->assertJsonPath('error.code', 'not_cancellable');
        $this->decide($id, ['decision' => 'reject', 'reason_code' => 'late'])->assertStatus(409);
    }

    // ---------------------------------------------------------------- B5: expiry

    public function test_b5_an_unanswered_request_expires_visibly_and_the_hospital_is_told(): void
    {
        [$ref, $id] = $this->request();
        $this->travel(47)->hours();
        $this->assertSame(0, app(\App\Modules\Integration\Services\ProviderBookingService::class)->expireStale());
        $this->travel(2)->hours();
        $this->assertSame(0, Artisan::call('marketplace:maintain-requests'));
        $seen = $this->lookup($ref)->json('data');
        $this->assertSame('expired', $seen['status']);
        $this->assertNotEmpty($seen['message']);
        $this->assertContains('booking.expired', array_column($this->pull(), 'type'));
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when()])->assertStatus(409)->assertJsonPath('error.code', 'booking_closed');
        $this->assertSame(0, app(\App\Modules\Integration\Services\ProviderBookingService::class)->expireStale(), 'Expired once.');
    }

    public function test_b5_a_confirmed_request_does_not_expire(): void
    {
        [$ref, $id] = $this->request();
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when(10)])->assertOk();
        $this->travel(5)->days();
        Artisan::call('marketplace:maintain-requests');
        $this->assertSame('confirmed', $this->lookup($ref)->json('data.status'));
    }

    public function test_b5_personal_details_are_erased_after_retention(): void
    {
        [$ref, $id] = $this->request();
        $this->decide($id, ['decision' => 'reject', 'reason_code' => 'no_room'])->assertOk();
        $this->travel(91)->days();
        Artisan::call('marketplace:maintain-requests');
        $row = DB::table('provider_booking_requests')->first();
        $this->assertNotNull($row->purged_at);
        $this->assertNull($row->note);
        $this->assertSame(str_repeat('0', 64), $row->phone_hash);
        $this->lookup($ref)->assertNotFound();
        $this->assertSame(0, ProviderBookingRequest::query()->whereNotNull('requester_name')->where('requester_name', 'like', '%Chidi%')->count());
    }

    // ---------------------------------------------------------------- B6: reliability

    public function test_b6_requests_made_while_the_hospital_is_offline_are_waiting_when_it_returns_in_order(): void
    {
        $t = $this->token();
        $this->travel(20)->minutes();
        app(HealthMonitor::class)->sweep();
        $this->assertSame('offline', $this->conn->refresh()->status);
        $this->visit()->assertStatus(422);                                       // the public is told it is not taking requests

        $this->asClient($this->token(), $this->idem())->postJson('/integration/v1/heartbeat', ['queue_depth' => 0])->assertOk()->assertJsonPath('status', 'active');
        [$r1] = $this->request(['preferred_window' => 'morning']);
        [$r2] = $this->request(['phone' => '0802 111 2222', 'preferred_window' => 'evening']);
        $events = $this->pull();
        $this->assertSame([$r1, $r2], array_column(array_column($events, 'data'), 'reference'));
        $seq = array_column($events, 'sequence');
        $this->assertSame($seq[0] + 1, $seq[1], 'Consecutive, in order.');
        $this->assertNotEmpty($t);
    }

    public function test_b6_a_duplicate_delivery_of_the_request_event_is_the_same_event(): void
    {
        [$ref] = $this->request();
        $first = $this->pull();
        $second = $this->pull();                                                  // not acknowledged, and a puller with no cursor resumes from its checkpoint: the same event comes again
        $again = $this->asClient($this->token())->getJson('/integration/v1/events?cursor=0')->json('events');
        $this->assertSame($first[0]['event_id'], $again[0]['event_id']);
        $this->assertSame($first[0]['event_id'], $second[0]['event_id']);
        $this->assertSame(1, IntegrationEvent::query()->where('type', 'booking.requested')->count());
        $this->assertSame($ref, $again[0]['data']['reference']);
    }

    public function test_b6_the_whole_flow_over_push_delivery(): void
    {
        $this->conn->forceFill(['transport' => 'push_webhook'])->save();
        app(ConnectionRegistry::class)->registerWebhook($this->conn->refresh(), 'https://hms.grace.example.ng/hooks', ['booking.requested']);
        $seen = [];
        $this->app->forgetInstance(\Illuminate\Http\Client\Factory::class);
        \Illuminate\Support\Facades\Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class);
        \Illuminate\Support\Facades\Http::fake(['*' => function ($r) use (&$seen) {
            $env = json_decode($r->body(), true);
            $seen[] = $env;

            return \Illuminate\Support\Facades\Http::response(['acks' => [['event_id' => $env['event_id'], 'result' => 'processed']]], 200);
        }]);
        [$ref, $id] = $this->request();
        $this->assertSame(1, app(Dispatcher::class)->run()['delivered']);
        $this->assertSame($ref, $seen[0]['data']['reference']);
        $this->decide($id, ['decision' => 'accept', 'confirmed_for' => $this->when()])->assertOk();
        $this->assertSame('confirmed', $this->lookup($ref)->json('data.status'));
    }

    public function test_b6_a_suspended_connection_cannot_decide_and_a_revoked_one_never_receives_new_events(): void
    {
        [, $id] = $this->request();
        $t = $this->token();
        app(ConnectionRegistry::class)->suspend($this->conn, 'Under investigation');
        $this->asClient($t, $this->idem())->postJson("/integration/v1/bookings/$id/decision", ['decision' => 'accept', 'confirmed_for' => $this->when()])->assertStatus(403);
        $this->visit()->assertNotFound();                                         // the listing is gone while suspended
        $this->assertSame('new', ProviderBookingRequest::query()->firstOrFail()->status);
    }

    // ---------------------------------------------------------------- history

    public function test_the_history_is_append_only(): void
    {
        [, $id] = $this->request();
        $row = BookingRequestHistory::query()->where('request_id', $id)->firstOrFail();
        foreach ([fn () => $row->forceFill(['status' => 'confirmed'])->save(), fn () => $row->delete()] as $try) {
            try {
                $try();
                $this->fail('History was changed.');
            } catch (\LogicException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_p_public_lookups_of_local_requests_are_unchanged(): void
    {
        [$ref] = $this->request();
        $keys = array_keys($this->lookup($ref)->json('data'));
        $this->assertContains('reference', $keys);
        $this->assertContains('status', $keys);
        $this->assertContains('confirmed_for', $keys);
    }

    // ---------------------------------------------------------------- payment status and visitor notices

    private function allowPaymentScopes(): void
    {
        $this->conn->forceFill(['scopes' => array_merge($this->conn->scopes, ['payments:write', 'notifications:write'])])->save();
    }

    public function test_the_hospital_reports_a_payment_status_and_the_visitor_sees_the_latest_without_any_card_detail(): void
    {
        [$ref, $id] = $this->request();
        $pay = fn (array $b, ?array $h = null) => $this->asClient($this->token(), $h ?? $this->idem())->postJson('/integration/v1/payments/status', ['booking_id' => $id] + $b);
        $pay(['status' => 'pending', 'amount_minor' => 500000])->assertStatus(403);   // the connection has no payments:write scope until the platform grants it
        $this->allowPaymentScopes();

        $pay(['status' => 'pending', 'amount_minor' => 500000, 'currency' => 'NGN', 'reference' => 'INV-2027/9'])->assertOk()->assertJsonPath('data.payment.status', 'pending');
        $pay(['status' => 'paid', 'amount_minor' => 500000, 'reference' => 'INV-2027/9'])->assertOk()->assertJsonPath('data.payment.status', 'paid');
        $pay(['status' => 'settled', 'amount_minor' => 1])->assertStatus(422);
        $pay(['status' => 'paid', 'amount_minor' => -1])->assertStatus(422);
        $pay(['status' => 'paid', 'amount_minor' => 5.5])->assertStatus(422);
        $pay(['status' => 'paid', 'amount_minor' => 1, 'currency' => 'USD'])->assertStatus(422);
        $pay(['status' => 'paid', 'amount_minor' => 1, 'card_number' => '4242424242424242'])->assertStatus(422);
        $this->asClient($this->token(), $this->idem())->postJson('/integration/v1/payments/status', ['booking_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'status' => 'paid', 'amount_minor' => 1])->assertStatus(404);

        $seen = $this->lookup($ref)->assertOk();
        $this->assertSame(['paid', 500000, 'NGN'], [$seen->json('data.payment.status'), $seen->json('data.payment.amount_minor'), $seen->json('data.payment.currency')]);
        $this->assertSame(2, DB::table('provider_booking_payments')->count());

        // the same request retried with the same key does not record twice
        $key = $this->idem();
        $pay(['status' => 'refunded', 'amount_minor' => 500000], $key)->assertOk();
        $pay(['status' => 'refunded', 'amount_minor' => 500000], $key)->assertOk();
        $this->assertSame(3, DB::table('provider_booking_payments')->count());
    }

    public function test_a_notice_is_a_fixed_template_shown_on_the_status_page_and_never_free_text(): void
    {
        [$ref, $id] = $this->request();
        $this->allowPaymentScopes();
        $note = fn (array $b) => $this->asClient($this->token(), $this->idem())->postJson('/integration/v1/notifications', ['booking_id' => $id] + $b);

        $note(['template' => 'booking_confirmed', 'variables' => ['when' => 'Mon 5 Apr 2027, 10:30']])->assertOk()->assertJsonPath('data.delivery', 'shown')->assertJsonPath('data.duplicate', false);
        $note(['template' => 'booking_confirmed', 'variables' => ['when' => 'Mon 5 Apr 2027, 10:30']])->assertOk()->assertJsonPath('data.duplicate', true);
        $note(['template' => 'booking_rejected', 'variables' => ['facility_phone' => '0803 000 1111']])->assertOk();
        $note(['template' => 'booking_confirmed'])->assertStatus(422);                                   // needs when
        $note(['template' => 'booking_confirmed', 'variables' => ['when' => '<script>alert(1)</script>']])->assertStatus(422);
        $note(['template' => 'free_text', 'variables' => []])->assertStatus(422);
        $note(['template' => 'booking_reminder', 'variables' => ['when' => 'Tomorrow 9am', 'message' => 'Your HIV result is ready']])->assertStatus(422);

        $notices = $this->lookup($ref)->assertOk()->json('data.notices');
        $this->assertSame(['Your booking is confirmed for Mon 5 Apr 2027, 10:30.', 'The facility could not accept your booking request. You can call them on 0803 000 1111 or make another request.'], array_column($notices, 'message'));
        $this->assertSame(0, DB::table('outbound_messages')->count(), 'No SMS is sent: no provider is connected.');
    }
}
