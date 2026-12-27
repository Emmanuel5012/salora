<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** The emergency department as its screens use it. The rules of triage, treatment and closing are in OperationsTest, resuscitation in TheatreAndResuscitationTest. */
class EmergencyTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $nurse;

    private $doctor;

    private $other;

    private $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Emergency Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->other = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function arrive(array $with = []): string
    {
        return $this->as($this->nurse)->postJson('/api/v1/emergency/visits', $with + ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'arrival_mode' => 'walk_in', 'complaint' => 'Chest pain'])->assertCreated()->json('data.id');
    }

    private function triage(string $visit, string $category = 'yellow')
    {
        return $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$visit}/triage", ['category' => $category, 'findings' => 'Awake, breathing well'])->assertOk();
    }

    private function show(string $visit, $as = null): array
    {
        return $this->as($as ?? $this->doctor)->getJson("/api/v1/emergency/visits/{$visit}")->assertOk()->json('data');
    }

    public function test_a_visit_names_people_and_says_what_each_reader_may_do(): void
    {
        $id = $this->arrive();
        $may = fn (array $v) => array_keys(array_filter($v['allowed']));
        $new = $this->show($id);
        $this->assertSame([$this->patient->fullName(), $this->patient->date_of_birth->toDateString(), $this->nurse->name], [$new['patient']['name'], $new['patient']['date_of_birth'], $new['registered_by_name']]);
        $this->assertSame(['triage', 'record', 'resuscitate', 'leave', 'die'], $may($new));

        $this->triage($id);
        $this->assertContains('treat', $may($this->show($id)));
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/start-treatment")->assertOk()->assertJsonPath('data.mine', true)->assertJsonPath('data.clinician_name', $this->doctor->name);

        $seen = $this->show($id, $this->nurse);
        $this->assertSame(['triage', 'treat', 'record', 'resuscitate', 'discharge', 'transfer', 'admit'], $may($seen), 'A nurse records no death; nobody leaves unseen once a doctor is there.');
        $this->assertFalse($seen['mine']);
        $this->assertSame([['yellow', 'Awake, breathing well', $this->nurse->name]], array_map(fn ($a) => [$a['category'], $a['findings'], $a['assessed_by_name']], $seen['assessments']));

        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$id}/close", ['outcome' => 'discharged', 'note' => 'Come back if it gets worse'])->assertOk();
        $this->assertSame([], $may($this->show($id)));
    }

    public function test_the_board_shows_who_is_here_who_left_and_every_visit_of_one_patient(): void
    {
        $gone = $this->arrive();
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$gone}/close", ['outcome' => 'lwbs'])->assertOk();
        $long = $this->arrive();
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$long}/close", ['outcome' => 'lwbs'])->assertOk();
        DB::table('ed_visits')->where('id', $long)->update(['closed_at' => now()->subDays(3), 'arrived_at' => now()->subDays(3)]);
        $here = $this->arrive();
        $stranger = $this->arrive(['patient_id' => null, 'temp_label' => 'Woman, about 40']);
        $board = fn (string $query = '') => array_column($this->as($this->nurse)->getJson('/api/v1/emergency/board'.$query)->assertOk()->json('data'), 'id');

        $this->assertSame([$here, $stranger], $board());
        $this->assertSame([$gone], $board('?state=closed'));
        $this->assertSame([$here, $gone, $long], $board("?state=all&patient_id={$this->patient->id}"));
        $this->as($this->nurse)->getJson('/api/v1/emergency/board?state=all')->assertStatus(422);      // everybody who was ever here is not a list to look at
        $this->as($this->member($this->org, 'Nurse', [$this->f2->id]))->getJson("/api/v1/emergency/board?state=all&patient_id={$this->patient->id}")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_one_person_is_not_put_on_the_board_twice(): void
    {
        $id = $this->arrive();
        $this->as($this->nurse)->postJson('/api/v1/emergency/visits', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'arrival_mode' => 'walk_in', 'complaint' => 'Again'])
            ->assertStatus(409)->assertJsonPath('error.code', 'already_here')->assertJsonPath('error.details.visit_id', $id);

        // Nor by saying later that somebody unknown is this patient.
        $stranger = $this->arrive(['patient_id' => null, 'temp_label' => 'Woman, about 40']);
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$stranger}/identify", ['patient_id' => $this->patient->id])->assertStatus(409)->assertJsonPath('error.details.visit_id', $id);
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$id}/close", ['outcome' => 'lwbs', 'note' => 'Entered twice'])->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$stranger}/identify", ['patient_id' => $this->patient->id])->assertOk();
    }

    public function test_notes_and_orders_are_written_on_a_visit_that_ends_with_the_emergency_visit(): void
    {
        $id = $this->arrive();
        $record = $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$id}/record")->assertOk()->json('data.encounter_id');
        $this->triage($id);
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/start-treatment")->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/record")->assertOk()->assertJsonPath('data.encounter_id', $record);

        $visit = $this->as($this->doctor)->getJson("/api/v1/encounters/{$record}")->assertOk()->json('data');
        $this->assertSame(['emergency', 'Chest pain', $this->membershipId($this->org, $this->doctor), true], [$visit['type'], $visit['chief_complaint'], $visit['attending_membership_id'], $visit['in_emergency']]);
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$record}/notes", ['type' => 'progress', 'content' => 'Pain is better after rest.'])->assertCreated();
        foreach ([['complete', ['disposition' => 'discharged']], ['cancel', ['reason' => 'By mistake']]] as [$how, $body]) {
            $this->as($this->doctor)->postJson("/api/v1/encounters/{$record}/{$how}", $body)->assertStatus(409)->assertJsonPath('error.code', 'in_emergency');
        }

        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/close", ['outcome' => 'transferred', 'note' => 'To the heart centre'])->assertOk();
        $this->assertSame(['completed', 'referred', false], array_values(array_intersect_key($this->as($this->doctor)->getJson("/api/v1/encounters/{$record}")->json('data'), array_flip(['status', 'disposition', 'in_emergency']))));
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/record")->assertStatus(409)->assertJsonPath('error.code', 'visit_closed');
        $this->assertSame(1, AuditLog::query()->where('action', 'encounter.started')->count());
    }

    public function test_an_unknown_patient_has_no_record_until_somebody_says_who_it_is(): void
    {
        $id = $this->arrive(['patient_id' => null, 'temp_label' => 'Man, about 30, blue shirt']);
        $this->assertTrue($this->show($id)['allowed']['identify']);
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/record")->assertStatus(409)->assertJsonPath('error.code', 'identity_required');
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$id}/identify", ['patient_id' => $this->patient->id])->assertOk()->assertJsonPath('data.patient.name', $this->patient->fullName());
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/record")->assertOk();
        $this->assertFalse($this->show($id)['allowed']['identify']);
    }

    public function test_an_admission_carries_the_visit_along(): void
    {
        $admin = $this->member($this->org, 'Hospital Administrator', [$this->f1->id]);
        $ward = $this->as($admin)->postJson('/api/v1/wards', ['facility_id' => $this->f1->id, 'name' => 'General', 'type' => 'general'])->json('data.id');
        $bed = $this->as($admin)->postJson("/api/v1/wards/{$ward}/beds", ['labels' => ['1']])->json('data.0.id');
        $id = $this->arrive();
        $this->triage($id);
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/start-treatment")->assertOk();
        $record = $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/record")->json('data.encounter_id');
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/close", ['outcome' => 'admitted', 'bed_id' => $bed, 'reason' => 'Needs a night of watching'])->assertOk();

        $stay = $this->show($id)['admission_id'];
        $this->assertSame([$record, $id], array_values((array) DB::table('admissions')->where('id', $stay)->first(['encounter_id', 'ed_visit_id'])));
        $this->assertSame(['completed', 'admitted'], array_values((array) DB::table('encounters')->where('id', $record)->first(['status', 'disposition'])));
    }

    public function test_whoever_treats_somebody_brought_in_from_elsewhere_sees_their_allergies(): void
    {
        $elsewhere = $this->makePatient($this->org, $this->f2);
        $this->as($this->doctor)->getJson("/api/v1/patients/{$elsewhere->id}/medical-history")->assertNotFound();
        $this->arrive(['patient_id' => $elsewhere->id]);
        $this->as($this->doctor)->getJson("/api/v1/patients/{$elsewhere->id}/medical-history")->assertOk();
    }

    public function test_the_doctors_are_told_once_when_somebody_is_triaged_red(): void
    {
        $told = fn () => DB::table('user_notifications')->where('kind', 'emergency_red')->whereIn('user_id', [$this->nurse->id, $this->doctor->id, $this->other->id])->pluck('user_id')->sort()->values()->all();
        $id = $this->arrive();
        $this->triage($id, 'yellow');
        $this->assertSame([], $told());
        $this->triage($id, 'red');
        $this->triage($id, 'red');
        $this->assertSame([$this->doctor->id, $this->other->id], $told());
        $this->assertStringNotContainsString($this->patient->last_name, json_encode(DB::table('user_notifications')->get()), 'A notice never names the patient.');

        $seen = $this->arrive(['patient_id' => null, 'temp_label' => 'Man on a stretcher']);
        $this->triage($seen, 'orange');
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$seen}/start-treatment")->assertOk();
        $this->triage($seen, 'red');
        $this->assertCount(2, $told(), 'A doctor is with them already.');
    }

    public function test_a_resuscitation_shows_on_the_board_and_has_to_end_before_the_visit_does(): void
    {
        $id = $this->arrive();
        $this->triage($id, 'red');
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/start-treatment")->assertOk();
        $resus = $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$id}/resuscitation")->assertCreated()->json('data');
        $this->as($this->nurse)->postJson("/api/v1/emergency/resuscitations/{$resus['id']}/events", ['kind' => 'compressions', 'detail' => 'Started'])->assertCreated();
        $this->assertSame($resus['id'], $this->as($this->doctor)->getJson('/api/v1/emergency/board')->json('data.0.resuscitation.id'));
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/close", ['outcome' => 'discharged'])->assertStatus(409)->assertJsonPath('error.code', 'resuscitation_running');

        $this->as($this->doctor)->postJson("/api/v1/emergency/resuscitations/{$resus['id']}/end", ['outcome' => 'rosc'])->assertOk();
        $this->as($this->doctor)->getJson("/api/v1/emergency/visits/{$id}/resuscitations")->assertOk()->assertJsonPath('data.0.started_by_name', $this->nurse->name)->assertJsonPath('data.0.events.0.recorded_by_name', $this->nurse->name);
        $this->assertSame([null, 1], [$this->show($id)['resuscitation'], $this->show($id)['resuscitations']]);
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$id}/close", ['outcome' => 'discharged'])->assertOk();
    }

    public function test_the_doctors_of_a_place_are_listed_without_the_wards(): void
    {
        $away = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $here = array_column($this->as($this->nurse)->getJson("/api/v1/emergency/clinicians?facility_id={$this->f1->id}")->assertOk()->json('data'), 'membership_id');
        $this->assertSame([true, true, false, false], array_map(fn ($u) => in_array($this->membershipId($this->org, $u), $here, true), [$this->doctor, $this->other, $away, $this->nurse]));
        $this->as($this->nurse)->getJson("/api/v1/emergency/clinicians?facility_id={$this->f2->id}")->assertNotFound();
    }
}
