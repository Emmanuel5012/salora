<?php

namespace Tests\Feature;

use App\Modules\Scheduling\Models\ScheduleSlot;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class SchedulingTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $facility;

    private $doctor;

    private string $doctorMembership;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        // Freeze "now" at 08:00 UTC (09:00 in Lagos) so day-boundary logic is deterministic.
        $this->travelTo(CarbonImmutable::parse('2027-03-02 08:00:00', 'UTC'));
        $this->org = $this->makeOrg();
        $this->facility = $this->makeFacility($this->org, 'F1');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->facility->id]);
        $this->doctorMembership = $this->membershipId($this->org, $this->doctor);
    }

    private function receptionist(?array $facilityIds = null)
    {
        return $this->member($this->org, 'Receptionist', $facilityIds ?? [$this->facility->id]);
    }

    private function slotAt(string $utc, int $minutes = 30): ScheduleSlot
    {
        return $this->makeSlot($this->org, $this->facility, $this->doctorMembership, CarbonImmutable::parse($utc, 'UTC'), $minutes);
    }

    private function book($user, $slot, $patient)
    {
        return $this->actingAsMember($user, $this->org)->postJson('/api/v1/appointments', ['patient_id' => $patient->id, 'slot_id' => $slot->id, 'reason' => 'Review']);
    }

    // ------------------------------------------------------------ schedules and slots

    public function test_a_schedule_generates_bookable_slots_in_facility_local_time(): void
    {
        $admin = $this->member($this->org, 'Hospital Administrator');
        $res = $this->actingAsMember($admin, $this->org)->postJson('/api/v1/doctor-schedules', [
            'facility_id' => $this->facility->id, 'provider_membership_id' => $this->doctorMembership, 'weekday' => 3, // Wednesday
            'start_time' => '09:00', 'end_time' => '11:00', 'slot_minutes' => 30, 'valid_from' => '2027-03-01',
        ])->assertCreated();

        $this->assertGreaterThan(0, $res->json('meta.slots_created'));
        $first = DB::table('schedule_slots')->orderBy('starts_at')->first();
        // 09:00 Africa/Lagos (UTC+1) is stored as 08:00 UTC.
        $this->assertSame('08:00:00', substr($first->starts_at, 11));
        $this->assertSame(4, DB::table('schedule_slots')->whereDate('starts_at', substr($first->starts_at, 0, 10))->count());

        // Regenerating is idempotent.
        $schedule = $res->json('data.id');
        $again = $this->actingAsMember($admin, $this->org)->postJson("/api/v1/doctor-schedules/{$schedule}/generate-slots", ['from' => '2027-03-02', 'to' => '2027-03-30'])->assertOk();
        $this->assertSame(0, $again->json('data.slots_created'));
    }

    public function test_only_clinicians_can_own_a_schedule(): void
    {
        $admin = $this->member($this->org, 'Hospital Administrator');
        $nurse = $this->member($this->org, 'Nurse', [$this->facility->id]);

        $this->actingAsMember($admin, $this->org)->postJson('/api/v1/doctor-schedules', [
            'facility_id' => $this->facility->id, 'provider_membership_id' => $this->membershipId($this->org, $nurse), 'weekday' => 1,
            'start_time' => '09:00', 'end_time' => '10:00', 'slot_minutes' => 30, 'valid_from' => '2027-03-01',
        ])->assertStatus(422);
    }

    // ------------------------------------------------------------ booking and double-booking

    public function test_booking_a_slot_confirms_the_appointment_and_takes_the_slot(): void
    {
        $slot = $this->slotAt('2027-03-03 09:00:00');
        $patient = $this->makePatient($this->org, $this->facility);

        $res = $this->book($this->receptionist(), $slot, $patient)->assertCreated()->assertJsonPath('data.status', 'confirmed');

        $this->assertSame('booked', DB::table('schedule_slots')->where('id', $slot->id)->value('status'));
        $this->assertSame($res->json('data.id'), DB::table('schedule_slots')->where('id', $slot->id)->value('appointment_id'));
        $this->assertSame($this->doctorMembership, $res->json('data.provider_membership_id'), 'Provider comes from the slot, not the client.');
        $this->assertSame(1, DB::table('appointment_history')->count());
    }

    public function test_two_patients_cannot_book_the_same_slot(): void
    {
        $slot = $this->slotAt('2027-03-03 09:00:00');
        $one = $this->makePatient($this->org, $this->facility);
        $two = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();

        $this->book($reception, $slot, $one)->assertCreated();
        $this->book($reception, $slot, $two)->assertStatus(409)->assertJsonPath('error.code', 'slot_unavailable');

        $this->assertSame(1, DB::table('appointments')->where('slot_id', $slot->id)->count(), 'The losing request must leave no appointment behind.');
    }

    public function test_the_database_itself_refuses_a_second_claim_on_a_slot(): void
    {
        $slot = $this->slotAt('2027-03-03 09:00:00');
        $claim = fn (string $appointmentId) => DB::table('schedule_slots')->where('id', $slot->id)->where('status', 'open')
            ->update(['status' => 'booked', 'appointment_id' => $appointmentId]);

        $this->assertSame(1, $claim('01HAPPOINTMENT000000000001'));
        $this->assertSame(0, $claim('01HAPPOINTMENT000000000002'), 'The conditional UPDATE is the atomic guard against double booking.');
    }

    public function test_a_patient_cannot_hold_two_overlapping_appointments(): void
    {
        $a = $this->slotAt('2027-03-03 09:00:00');
        $overlapping = $this->slotAt('2027-03-03 09:15:00');
        $patient = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();

        $this->book($reception, $a, $patient)->assertCreated();
        $this->book($reception, $overlapping, $patient)->assertStatus(409)->assertJsonPath('error.code', 'patient_double_booked');
        $this->assertSame('open', DB::table('schedule_slots')->where('id', $overlapping->id)->value('status'));
    }

    public function test_past_slots_cannot_be_booked(): void
    {
        $past = $this->slotAt('2027-03-02 07:00:00');
        $patient = $this->makePatient($this->org, $this->facility);

        $this->book($this->receptionist(), $past, $patient)->assertStatus(409)->assertJsonPath('error.code', 'slot_unavailable');
    }

    // ------------------------------------------------------------ cancel / reschedule

    public function test_cancelling_frees_the_slot_for_someone_else(): void
    {
        $slot = $this->slotAt('2027-03-03 09:00:00');
        $one = $this->makePatient($this->org, $this->facility);
        $two = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();
        $id = $this->book($reception, $slot, $one)->json('data.id');

        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$id}/cancel", [])->assertStatus(422); // reason required
        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$id}/cancel", ['reason' => 'Patient called'])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->assertSame('open', DB::table('schedule_slots')->where('id', $slot->id)->value('status'));
        $this->book($reception, $slot, $two)->assertCreated();
        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$id}/confirm")->assertStatus(422)->assertJsonPath('error.code', 'invalid_transition');
    }

    public function test_rescheduling_moves_the_booking_atomically(): void
    {
        $old = $this->slotAt('2027-03-03 09:00:00');
        $new = $this->slotAt('2027-03-03 10:00:00');
        $taken = $this->slotAt('2027-03-03 11:00:00');
        $patient = $this->makePatient($this->org, $this->facility);
        $other = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();
        $id = $this->book($reception, $old, $patient)->json('data.id');
        $this->book($reception, $taken, $other)->assertCreated();

        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$id}/reschedule", ['slot_id' => $taken->id, 'reason' => 'Patient asked for later'])->assertStatus(409);
        $this->assertSame('booked', DB::table('schedule_slots')->where('id', $old->id)->value('status'), 'A failed reschedule must keep the original slot.');

        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$id}/reschedule", ['slot_id' => $new->id, 'reason' => 'Patient asked for later'])->assertOk();
        $this->assertSame('open', DB::table('schedule_slots')->where('id', $old->id)->value('status'));
        $this->assertSame($id, DB::table('schedule_slots')->where('id', $new->id)->value('appointment_id'));
    }

    // ------------------------------------------------------------ request-based flow

    public function test_request_then_confirm_with_a_slot(): void
    {
        $slot = $this->slotAt('2027-03-04 09:00:00');
        $patient = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();

        $id = $this->actingAsMember($reception, $this->org)->postJson('/api/v1/appointments', [
            'patient_id' => $patient->id, 'facility_id' => $this->facility->id, 'preferred_at' => '2027-03-04T09:00:00Z',
        ])->assertCreated()->assertJsonPath('data.status', 'requested')->json('data.id');

        $this->assertSame('open', DB::table('schedule_slots')->where('id', $slot->id)->value('status'), 'A request holds nothing until confirmed.');
        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$id}/confirm", ['slot_id' => $slot->id])->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertSame('booked', DB::table('schedule_slots')->where('id', $slot->id)->value('status'));
    }

    // ------------------------------------------------------------ check-in, queue, walk-ins

    public function test_check_in_creates_a_queue_ticket_and_the_visit_progresses(): void
    {
        $slot = $this->slotAt('2027-03-02 10:00:00');   // later today
        $patient = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();
        $apptId = $this->book($reception, $slot, $patient)->json('data.id');
        $queue = $this->actingAsMember($reception, $this->org)->postJson('/api/v1/queues', ['facility_id' => $this->facility->id, 'name' => 'OPD'])->assertCreated()->json('data.id');

        $entry = $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$apptId}/check-in", ['queue_id' => $queue])
            ->assertCreated()->assertJsonPath('data.ticket_number', 1)->json('data.id');
        $this->assertSame('checked_in', DB::table('appointments')->where('id', $apptId)->value('status'));

        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/queue-entries/{$entry}/complete")->assertStatus(422);   // cannot skip steps
        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/queue-entries/{$entry}/call")->assertOk();
        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/queue-entries/{$entry}/start")->assertOk();
        $this->assertSame('in_progress', DB::table('appointments')->where('id', $apptId)->value('status'));
        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/queue-entries/{$entry}/complete")->assertOk();
        $this->assertSame('completed', DB::table('appointments')->where('id', $apptId)->value('status'));
        $this->assertSame(['confirmed', 'checked_in', 'in_progress', 'completed'], DB::table('appointment_history')->where('appointment_id', $apptId)->orderBy('id')->pluck('to_status')->all());
    }

    public function test_check_in_is_only_possible_on_the_day(): void
    {
        $slot = $this->slotAt('2027-03-05 10:00:00');
        $patient = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();
        $apptId = $this->book($reception, $slot, $patient)->json('data.id');
        $queue = $this->actingAsMember($reception, $this->org)->postJson('/api/v1/queues', ['facility_id' => $this->facility->id, 'name' => 'OPD'])->json('data.id');

        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$apptId}/check-in", ['queue_id' => $queue])
            ->assertStatus(422)->assertJsonPath('error.code', 'not_today');
    }

    public function test_walk_ins_get_sequential_tickets_and_emergencies_jump_the_queue(): void
    {
        $reception = $this->receptionist();
        $queue = $this->actingAsMember($reception, $this->org)->postJson('/api/v1/queues', ['facility_id' => $this->facility->id, 'name' => 'OPD'])->json('data.id');
        $p1 = $this->makePatient($this->org, $this->facility);
        $p2 = $this->makePatient($this->org, $this->facility);
        $p3 = $this->makePatient($this->org, $this->facility);

        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/queues/{$queue}/walk-in", ['patient_id' => $p1->id, 'reason' => 'Fever'])->assertCreated()->assertJsonPath('data.ticket_number', 1);
        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/queues/{$queue}/walk-in", ['patient_id' => $p2->id])->assertCreated()->assertJsonPath('data.ticket_number', 2);
        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/queues/{$queue}/walk-in", ['patient_id' => $p3->id, 'priority' => 'emergency'])->assertCreated()->assertJsonPath('data.ticket_number', 3);

        $board = $this->actingAsMember($reception, $this->org)->getJson("/api/v1/queues/{$queue}")->assertOk()->json('entries');
        $this->assertSame($p3->mrn, $board[0]['patient']['mrn'], 'The board says who is waiting, with one lookup for all rows.');
        $this->assertSame(['date_of_birth', 'id', 'mrn', 'name', 'sex'], collect(array_keys($board[0]['patient']))->sort()->values()->all());
        $order = collect($board)->pluck('ticket_number')->all();
        $this->assertSame([3, 1, 2], $order);
        $this->assertSame(3, DB::table('appointments')->where('type', 'walk_in')->where('status', 'checked_in')->count());
    }

    public function test_a_merged_or_inactive_patient_cannot_be_booked(): void
    {
        $slot = $this->slotAt('2027-03-03 09:00:00');
        $patient = $this->makePatient($this->org, $this->facility);
        $this->inTenant($this->org, fn () => $patient->forceFill(['status' => 'inactive'])->save());

        $this->book($this->receptionist(), $slot, $patient)->assertStatus(422);
    }

    // ------------------------------------------------------------ no-show, waiting list

    public function test_no_show_requires_the_grace_period_and_is_counted(): void
    {
        $slot = $this->slotAt('2027-03-02 08:30:00');   // starts 30 min from "now"
        $patient = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();
        $id = $this->book($reception, $slot, $patient)->json('data.id');

        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$id}/no-show")->assertStatus(422)->assertJsonPath('error.code', 'too_early');

        $this->travelTo(CarbonImmutable::parse('2027-03-02 08:50:00', 'UTC'));
        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$id}/no-show")->assertOk()->assertJsonPath('data.status', 'no_show');
        $this->actingAsMember($reception, $this->org)->getJson("/api/v1/patients/{$patient->id}")->assertJsonPath('data.no_show_count', 1);
    }

    public function test_a_cancelled_slot_is_offered_to_the_waiting_list_but_never_auto_booked(): void
    {
        $slot = $this->slotAt('2027-03-03 09:00:00');
        $booked = $this->makePatient($this->org, $this->facility);
        $waiting = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();
        $apptId = $this->book($reception, $slot, $booked)->json('data.id');
        $entry = $this->actingAsMember($reception, $this->org)->postJson('/api/v1/waiting-list', ['facility_id' => $this->facility->id, 'patient_id' => $waiting->id])->assertCreated()->json('data.id');

        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$apptId}/cancel", ['reason' => 'Travelling'])->assertOk();

        $row = DB::table('appointment_waitlist')->where('id', $entry)->first();
        $this->assertSame('offered', $row->status);
        $this->assertSame($slot->id, $row->offered_slot_id);
        $this->assertSame('open', DB::table('schedule_slots')->where('id', $slot->id)->value('status'), 'An offer must not consume the slot.');
    }

    // ------------------------------------------------------------ scope and isolation

    public function test_facility_scoped_staff_cannot_touch_other_facilities(): void
    {
        $f2 = $this->makeFacility($this->org, 'F2');
        $slotF2 = $this->makeSlot($this->org, $f2, $this->doctorMembership, CarbonImmutable::parse('2027-03-03 09:00:00', 'UTC'));
        $patient = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();

        $this->book($reception, $slotF2, $patient)->assertNotFound();
        $this->assertSame([], $this->actingAsMember($reception, $this->org)->getJson('/api/v1/slots?facility_id='.$f2->id)->json('data'));

        $receptionF2 = $this->member($this->org, 'Receptionist', [$f2->id]);
        $apptF2 = $this->book($receptionF2, $slotF2, $patient)->assertCreated()->json('data.id');
        $this->actingAsMember($reception, $this->org)->getJson("/api/v1/appointments/{$apptF2}")->assertNotFound();
        $this->actingAsMember($reception, $this->org)->postJson("/api/v1/appointments/{$apptF2}/cancel", ['reason' => 'sneaky'])->assertNotFound();
    }

    public function test_other_organizations_cannot_see_or_book_our_slots_and_appointments(): void
    {
        $slot = $this->slotAt('2027-03-03 09:00:00');
        $patient = $this->makePatient($this->org, $this->facility);
        $apptId = $this->book($this->receptionist(), $slot, $patient)->json('data.id');

        $b = $this->makeOrg('Org B');
        $fb = $this->makeFacility($b, 'FB');
        $patientB = $this->makePatient($b, $fb);
        $receptionB = $this->member($b, 'Receptionist', [$fb->id]);

        $this->actingAsMember($receptionB, $b)->getJson("/api/v1/appointments/{$apptId}")->assertNotFound();
        $this->actingAsMember($receptionB, $b)->postJson('/api/v1/appointments', ['patient_id' => $patientB->id, 'slot_id' => $slot->id])->assertNotFound();
        $this->assertSame([], $this->actingAsMember($receptionB, $b)->getJson('/api/v1/slots')->json('data'));
    }

    public function test_the_database_rejects_an_appointment_for_another_tenants_patient(): void
    {
        $b = $this->makeOrg('Org B');
        $patientB = $this->makePatient($b, $this->makeFacility($b, 'FB'));

        $this->expectException(QueryException::class);
        DB::table('appointments')->insert([
            'id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $this->org->id, 'facility_id' => $this->facility->id,
            'patient_id' => $patientB->id, 'type' => 'scheduled', 'status' => 'confirmed', 'starts_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_appointment_list_names_the_patient_only_for_staff_who_may_see_patients(): void
    {
        $slot = $this->slotAt('2027-03-02 10:00:00');
        $patient = $this->makePatient($this->org, $this->facility);
        $reception = $this->receptionist();
        $this->book($reception, $slot, $patient)->assertCreated();

        $row = $this->actingAsMember($reception, $this->org)->getJson('/api/v1/appointments')->assertOk()->json('data.0');
        $this->assertSame($patient->id, $row['patient']['id']);
        $this->assertSame($patient->fullName(), $row['patient']['name']);
        $this->assertSame(['id', 'mrn', 'name', 'date_of_birth', 'sex'], array_keys($row['patient']), 'Only the identity card is added, nothing clinical.');

        $manager = $this->member($this->org, 'Facility Manager', [$this->facility->id]);      // may see appointments but not patients
        $row = $this->actingAsMember($manager, $this->org)->getJson('/api/v1/appointments')->assertOk()->json('data.0');
        $this->assertNull($row['patient']);
        $this->assertSame($patient->id, $row['patient_id']);
    }

    public function test_roles_without_scheduling_permission_are_refused(): void
    {
        $slot = $this->slotAt('2027-03-03 09:00:00');
        $patient = $this->makePatient($this->org, $this->facility);
        $cashier = $this->member($this->org, 'Cashier', [$this->facility->id]);

        $this->book($cashier, $slot, $patient)->assertForbidden();
        $this->actingAsMember($cashier, $this->org)->getJson('/api/v1/appointments')->assertForbidden();
    }

    // ------------------------------------------------------------ rescheduling rules

    private function reschedule(string $id, string $slotId, ?string $reason = 'Patient asked for a later time')
    {
        return $this->actingAsMember($this->receptionist(), $this->org)->postJson("/api/v1/appointments/{$id}/reschedule", array_filter(['slot_id' => $slotId, 'reason' => $reason]));
    }

    public function test_a_reschedule_needs_a_reason_and_leaves_a_trail(): void
    {
        $old = $this->slotAt('2027-03-03 09:00:00');
        $new = $this->slotAt('2027-03-03 10:30:00');
        $id = $this->book($this->receptionist(), $old, $this->makePatient($this->org, $this->facility))->json('data.id');

        $this->reschedule($id, $new->id, null)->assertStatus(422);
        $this->reschedule($id, $new->id, 'x')->assertStatus(422);
        $this->assertSame('booked', DB::table('schedule_slots')->where('id', $old->id)->value('status'));

        $r = $this->reschedule($id, $new->id)->assertOk()->json('data');
        $this->assertSame(1, $r['reschedule_count']);
        $note = DB::table('appointment_history')->where('appointment_id', $id)->orderByDesc('id')->value('note');
        $this->assertStringContainsString('from 2027-03-03 09:00 UTC to 2027-03-03 10:30 UTC', $note);
        $this->assertStringContainsString('Patient asked for a later time', $note);
    }

    public function test_the_same_slot_and_started_appointments_are_refused(): void
    {
        $slot = $this->slotAt('2027-03-03 09:00:00');
        $other = $this->slotAt('2027-03-03 10:00:00');
        $id = $this->book($this->receptionist(), $slot, $this->makePatient($this->org, $this->facility))->json('data.id');
        $this->reschedule($id, $slot->id)->assertStatus(422)->assertJsonPath('error.code', 'same_slot');

        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-03-03 09:30:00', 'UTC'));
        $this->reschedule($id, $other->id)->assertStatus(422)->assertJsonPath('error.code', 'already_started');
        $this->assertSame('booked', DB::table('schedule_slots')->where('id', $slot->id)->value('status'));
    }

    public function test_the_reschedule_limit_is_a_hospital_policy(): void
    {
        config(['salora.scheduling.max_reschedules' => 1]);
        $a = $this->slotAt('2027-03-03 09:00:00');
        $b = $this->slotAt('2027-03-03 10:00:00');
        $c = $this->slotAt('2027-03-03 11:00:00');
        $id = $this->book($this->receptionist(), $a, $this->makePatient($this->org, $this->facility))->json('data.id');
        $this->reschedule($id, $b->id)->assertOk();
        $this->reschedule($id, $c->id)->assertStatus(422)->assertJsonPath('error.code', 'reschedule_limit');
        $this->assertSame('booked', DB::table('schedule_slots')->where('id', $b->id)->value('status'));
    }

    public function test_the_slot_given_up_is_offered_to_the_waiting_list(): void
    {
        $old = $this->slotAt('2027-03-03 09:00:00');
        $new = $this->slotAt('2027-03-03 10:00:00');
        $waiting = $this->makePatient($this->org, $this->facility);
        $id = $this->book($this->receptionist(), $old, $this->makePatient($this->org, $this->facility))->json('data.id');
        $entry = (string) \Illuminate\Support\Str::ulid();
        DB::table('appointment_waitlist')->insert(['id' => $entry, 'organization_id' => $this->org->id, 'facility_id' => $this->facility->id, 'patient_id' => $waiting->id, 'status' => 'waiting', 'created_at' => now(), 'updated_at' => now()]);

        $this->reschedule($id, $new->id)->assertOk();
        $this->assertSame('offered', DB::table('appointment_waitlist')->where('id', $entry)->value('status'));
        $this->assertSame($old->id, DB::table('appointment_waitlist')->where('id', $entry)->value('offered_slot_id'));
    }

    public function test_only_bookings_in_the_callers_facilities_can_be_rescheduled(): void
    {
        $old = $this->slotAt('2027-03-03 09:00:00');
        $new = $this->slotAt('2027-03-03 10:00:00');
        $id = $this->book($this->receptionist(), $old, $this->makePatient($this->org, $this->facility))->json('data.id');
        $other = $this->makeOrg('Other Org', 'professional');
        $outsider = $this->member($other, 'Receptionist', [$this->makeFacility($other, 'Z1')->id]);
        $this->actingAsMember($outsider, $other)->postJson("/api/v1/appointments/{$id}/reschedule", ['slot_id' => $new->id, 'reason' => 'Trying it on'])->assertNotFound();
        $this->assertSame('booked', DB::table('schedule_slots')->where('id', $old->id)->value('status'));
    }
}
