<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Scheduling\Models\WaitlistEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Recording a death: the patient record, what is closed and cancelled with it, who may do it, and reversal. */
class DeathRecordTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $doctor;

    private $doctorF2;

    private $nurse;

    private $admin;

    private $receptionist;

    private $patient;

    private string $bed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Death Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->doctorF2 = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->admin = $this->member($this->org, 'Hospital Administrator', [$this->f1->id]);
        $this->receptionist = $this->member($this->org, 'Receptionist', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1, ['date_of_birth' => '1950-03-01']);

        $ward = $this->as($this->admin)->postJson('/api/v1/wards', ['facility_id' => $this->f1->id, 'name' => 'Medical', 'type' => 'general'])->assertCreated()->json('data.id');
        $this->bed = $this->as($this->admin)->postJson("/api/v1/wards/{$ward}/beds", ['labels' => ['B1', 'B2']])->assertCreated()->json('data.0.id');
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function die(array $extra = [], $user = null, $patient = null)
    {
        return $this->as($user ?? $this->doctor)->postJson('/api/v1/patients/'.($patient ?? $this->patient)->id.'/death', $extra + ['facility_id' => $this->f1->id,
            'died_at' => now()->subHour()->toIso8601String(), 'place' => 'home', 'cause_of_death' => 'Cardiac arrest following myocardial infarction']);
    }

    private function patientStatus($patient = null): string
    {
        return DB::table('patients')->where('id', ($patient ?? $this->patient)->id)->value('status');
    }

    // ------------------------------------------------------------ the record

    public function test_a_doctor_records_a_death_and_the_patient_record_follows(): void
    {
        $res = $this->die()->assertCreated();
        $this->assertSame('standing', $res->json('data.status'));
        $this->assertSame('deceased', $this->patientStatus());
        $this->assertNotNull(DB::table('patients')->where('id', $this->patient->id)->value('deceased_at'));
        $this->assertStringNotContainsString('Cardiac', (string) DB::table('death_records')->value('cause_of_death'), 'Encrypted at rest.');
        $this->assertTrue(AuditLog::query()->where('action', 'patient.death_recorded')->where('entity_id', $this->patient->id)->exists());

        $this->assertCount(1, $this->as($this->doctor)->getJson('/api/v1/patients?status=deceased')->json('data'));
        $this->assertSame('Cardiac arrest following myocardial infarction', $this->as($this->doctor)->getJson("/api/v1/patients/{$this->patient->id}/death")->assertOk()->json('data.cause_of_death'));
        $this->assertNull($this->as($this->admin)->getJson("/api/v1/patients/{$this->patient->id}/death")->assertOk()->json('data.cause_of_death'), 'The cause is clinical text.');
    }

    public function test_only_a_doctor_with_access_to_the_facility_can_record_it(): void
    {
        $this->die([], $this->nurse)->assertForbidden();
        $this->die([], $this->admin)->assertForbidden();
        $this->die([], $this->receptionist)->assertForbidden();
        $this->die([], $this->doctorF2)->assertNotFound();   // the facility given is not theirs
        $this->assertSame('active', $this->patientStatus());
    }

    public function test_the_time_and_state_are_checked(): void
    {
        $this->die(['died_at' => now()->addDay()->toIso8601String()])->assertStatus(422)->assertJsonPath('error.code', 'died_at_in_future');
        $this->die(['died_at' => '1940-01-01T00:00:00Z'])->assertStatus(422)->assertJsonPath('error.code', 'died_before_birth');
        $this->die(['place' => 'moon'])->assertStatus(422);
        $this->die(['died_at' => null])->assertStatus(422);
        $this->assertSame('active', $this->patientStatus());

        $this->die()->assertCreated();
        $this->die()->assertStatus(409)->assertJsonPath('error.code', 'already_deceased');
        $this->assertSame(1, DB::table('death_records')->count());
    }

    public function test_a_deceased_patient_cannot_be_given_new_care(): void
    {
        $this->die()->assertCreated();
        $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->assertStatus(422)->assertJsonPath('error.code', 'patient_inactive');
        $this->as($this->admin)->postJson('/api/v1/admissions', ['patient_id' => $this->patient->id, 'bed_id' => $this->bed, 'source' => 'direct', 'reason' => 'Should not work'])->assertNotFound();
    }

    // ------------------------------------------------------------ what it closes

    public function test_recording_a_death_closes_what_was_open(): void
    {
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->assertCreated()->json('data.id');
        $rx = $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [['medication_name' => 'Aspirin', 'dose' => '75 mg', 'route' => 'oral', 'frequency' => 'daily']]])->assertCreated()->json('data.id');
        $adm = $this->as($this->nurse)->postJson('/api/v1/admissions', ['patient_id' => $this->patient->id, 'bed_id' => $this->bed, 'source' => 'direct', 'reason' => 'Chest pain'])->assertCreated()->json('data.id');

        $doctorMembership = $this->membershipId($this->org, $this->doctor);
        $slot = $this->makeSlot($this->org, $this->f1, $doctorMembership, CarbonImmutable::now('UTC')->addDays(3));
        $appt = $this->as($this->receptionist)->postJson('/api/v1/appointments', ['patient_id' => $this->patient->id, 'slot_id' => $slot->id, 'reason' => 'Review'])->assertCreated()->json('data.id');
        $this->inTenant($this->org, fn () => WaitlistEntry::query()->create(['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'status' => 'waiting']));
        $edVisit = $this->as($this->nurse)->postJson('/api/v1/emergency/visits', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'arrival_mode' => 'walk_in', 'complaint' => 'Collapse'])->assertCreated()->json('data.id');

        $effects = $this->die()->assertCreated()->json('data.effects');
        $this->assertSame(['admissions_discharged' => 1, 'encounters_closed' => 1, 'ed_visits_closed' => 1, 'appointments_cancelled' => 1, 'operations_cancelled' => 0, 'waitlist_cancelled' => 1, 'prescriptions_cancelled' => 1], $effects);

        $this->assertSame('discharged', DB::table('admissions')->where('id', $adm)->value('status'));
        $this->assertSame('deceased', DB::table('admissions')->where('id', $adm)->value('discharge_type'));
        $this->assertSame('cleaning', DB::table('beds')->where('id', $this->bed)->value('status'), 'The bed is released for cleaning.');
        $this->assertSame('completed', DB::table('encounters')->where('id', $enc)->value('status'));
        $this->assertSame('deceased', DB::table('encounters')->where('id', $enc)->value('disposition'));
        $this->assertSame('cancelled', DB::table('prescriptions')->where('id', $rx)->value('status'));
        $this->assertSame('cancelled', DB::table('appointments')->where('id', $appt)->value('status'));
        $this->assertSame('deceased', DB::table('ed_visits')->where('id', $edVisit)->value('status'));
        $this->assertSame(0, DB::table('appointment_waitlist')->whereIn('status', ['waiting', 'offered'])->count());
        $this->assertSame('Patient deceased', DB::table('appointments')->where('id', $appt)->value('cancel_reason'));
    }

    // ------------------------------------------------------------ the three clinical routes into it

    public function test_discharging_an_inpatient_as_deceased_records_the_death_in_one_step(): void
    {
        $adm = $this->as($this->nurse)->postJson('/api/v1/admissions', ['patient_id' => $this->patient->id, 'bed_id' => $this->bed, 'source' => 'direct', 'reason' => 'Sepsis'])->assertCreated()->json('data.id');

        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/discharge", ['type' => 'deceased', 'died_at' => now()->toIso8601String()])->assertForbidden();
        $this->as($this->doctor)->postJson("/api/v1/admissions/{$adm}/discharge", ['type' => 'deceased'])->assertStatus(422);
        // a bad time rolls the whole thing back: the patient is still admitted
        $this->as($this->doctor)->postJson("/api/v1/admissions/{$adm}/discharge", ['type' => 'deceased', 'died_at' => now()->addDays(2)->toIso8601String()])->assertStatus(422)->assertJsonPath('error.code', 'died_at_in_future');
        $this->assertSame('admitted', DB::table('admissions')->where('id', $adm)->value('status'));
        $this->assertSame('active', $this->patientStatus());

        $this->as($this->doctor)->postJson("/api/v1/admissions/{$adm}/discharge", ['type' => 'deceased', 'died_at' => now()->subMinutes(10)->toIso8601String(), 'cause_of_death' => 'Septic shock'])->assertOk();
        $this->assertSame('deceased', $this->patientStatus());
        $record = DB::table('death_records')->first();
        $this->assertSame($adm, $record->admission_id);
        $this->assertSame('ward', $record->place);
        $this->assertSame(0, json_decode($record->effects, true)['admissions_discharged'], 'The admission was closed by the discharge itself.');
    }

    public function test_discharging_as_anything_else_leaves_the_patient_alone(): void
    {
        $adm = $this->as($this->nurse)->postJson('/api/v1/admissions', ['patient_id' => $this->patient->id, 'bed_id' => $this->bed, 'source' => 'direct', 'reason' => 'Malaria'])->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/discharge", ['type' => 'discharged'])->assertOk();
        $this->assertSame('active', $this->patientStatus());
        $this->assertSame(0, DB::table('death_records')->count());
    }

    public function test_an_emergency_visit_closed_as_deceased_records_the_death_for_an_identified_patient(): void
    {
        $known = $this->as($this->nurse)->postJson('/api/v1/emergency/visits', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'arrival_mode' => 'ambulance', 'complaint' => 'Cardiac arrest'])->assertCreated()->json('data.id');
        $unknown = $this->as($this->nurse)->postJson('/api/v1/emergency/visits', ['facility_id' => $this->f1->id, 'temp_label' => 'Unknown adult male', 'arrival_mode' => 'ambulance', 'complaint' => 'Found collapsed'])->assertCreated()->json('data.id');

        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$known}/close", ['outcome' => 'deceased', 'died_at' => now()->toIso8601String()])->assertForbidden();
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$known}/close", ['outcome' => 'deceased'])->assertStatus(422);
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$known}/close", ['outcome' => 'deceased', 'died_at' => now()->subMinutes(5)->toIso8601String(), 'cause_of_death' => 'Cardiac arrest'])->assertOk()->assertJsonPath('data.status', 'deceased');
        $this->assertSame('deceased', $this->patientStatus());
        $this->assertSame('ed', DB::table('death_records')->value('place'));
        $this->assertSame($known, DB::table('death_records')->value('ed_visit_id'));

        // nobody to update for an unidentified patient: the visit closes and the death is recorded once they are identified
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$unknown}/close", ['outcome' => 'deceased'])->assertStatus(422);   // a time of death is needed even when nobody can be updated yet
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$unknown}/close", ['outcome' => 'deceased', 'died_at' => now()->subMinutes(5)->toIso8601String()])->assertOk();
        $this->assertSame(1, DB::table('death_records')->count());
    }

    public function test_completing_an_encounter_as_deceased_records_the_death(): void
    {
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'deceased', 'died_at' => now()->toIso8601String()])->assertForbidden();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'deceased'])->assertStatus(422);
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'deceased', 'died_at' => now()->subMinutes(3)->toIso8601String()])->assertOk()->assertJsonPath('data.disposition', 'deceased');
        $this->assertSame('deceased', $this->patientStatus());
        $this->assertSame($enc, DB::table('death_records')->value('encounter_id'));
        $this->assertSame(0, json_decode(DB::table('death_records')->value('effects'), true)['encounters_closed']);
    }

    // ------------------------------------------------------------ reversal

    public function test_a_mistaken_record_can_be_reversed_by_someone_entitled_to_and_stays_on_record(): void
    {
        $appt = $this->as($this->receptionist)->postJson('/api/v1/appointments', ['patient_id' => $this->patient->id, 'reason' => 'Review',
            'slot_id' => $this->makeSlot($this->org, $this->f1, $this->membershipId($this->org, $this->doctor), CarbonImmutable::now('UTC')->addDays(2))->id])->json('data.id');
        $this->die()->assertCreated();

        $this->as($this->doctor)->postJson("/api/v1/patients/{$this->patient->id}/death/reverse", ['reason' => 'Recorded on the wrong patient'])->assertForbidden();
        $this->as($this->admin)->postJson("/api/v1/patients/{$this->patient->id}/death/reverse", ['reason' => 'short'])->assertStatus(422);
        $res = $this->as($this->admin)->postJson("/api/v1/patients/{$this->patient->id}/death/reverse", ['reason' => 'Recorded on the wrong patient'])->assertOk();
        $this->assertSame('reversed', $res->json('data.status'));

        $this->assertSame('active', $this->patientStatus());
        $this->assertNull(DB::table('patients')->where('id', $this->patient->id)->value('deceased_at'));
        $this->assertSame(1, DB::table('death_records')->count(), 'The record is kept.');
        $this->assertSame('cancelled', DB::table('appointments')->where('id', $appt)->value('status'), 'What the death cancelled stays cancelled.');
        $this->assertTrue(AuditLog::query()->where('action', 'patient.death_reversed')->where('entity_id', $this->patient->id)->exists());
        $this->as($this->admin)->postJson("/api/v1/patients/{$this->patient->id}/death/reverse", ['reason' => 'Recorded on the wrong patient'])->assertStatus(404);

        $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->assertCreated();
        $this->die()->assertCreated();   // a genuine death later is recorded again
        $this->assertSame(2, DB::table('death_records')->count());
    }

    public function test_the_database_allows_one_standing_record_per_patient(): void
    {
        $this->die()->assertCreated();
        $row = (array) DB::table('death_records')->first();
        $row['id'] = (string) \Illuminate\Support\Str::ulid();
        $this->expectException(QueryException::class);
        DB::table('death_records')->insert($row);
    }

    public function test_a_death_is_not_visible_across_organizations(): void
    {
        $this->die()->assertCreated();
        $other = $this->makeOrg('Other Org', 'professional');
        $this->makeFacility($other, 'X1');
        $stranger = $this->member($other, 'Doctor', []);
        $this->actingAsMember($stranger, $other)->getJson("/api/v1/patients/{$this->patient->id}/death")->assertNotFound();
    }
}
