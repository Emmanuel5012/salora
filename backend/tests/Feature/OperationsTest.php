<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class OperationsTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $admin;      // Hospital Administrator: runs beds, does not read clinical text

    private $nurse;

    private $doctor;

    private $surgeon;

    private $anaesthetist;

    private $hr;

    private $p1;

    private $p2;

    private string $ward;

    private array $beds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Ops Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->admin = $this->member($this->org, 'Hospital Administrator', [$this->f1->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->surgeon = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->anaesthetist = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->hr = $this->member($this->org, 'Human Resources Officer', [$this->f1->id]);
        $this->p1 = $this->makePatient($this->org, $this->f1);
        $this->p2 = $this->makePatient($this->org, $this->f1);

        $this->ward = $this->as($this->admin)->postJson('/api/v1/wards', ['facility_id' => $this->f1->id, 'name' => 'Male Medical', 'type' => 'general'])->assertCreated()->json('data.id');
        foreach ($this->as($this->admin)->postJson("/api/v1/wards/{$this->ward}/beds", ['labels' => ['B1', 'B2', 'B3']])->assertCreated()->json('data') as $b) {
            $this->beds[$b['label']] = $b['id'];
        }
    }

    private function as($user, $org = null)
    {
        return $this->actingAsMember($user, $org ?? $this->org);
    }

    private function admit($patient, string $bed, array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->nurse)->postJson('/api/v1/admissions', array_merge(['patient_id' => $patient->id, 'bed_id' => $bed, 'source' => 'direct', 'reason' => 'Severe malaria with dehydration'], $extra));
    }

    private function bedStatus(string $bed): string
    {
        return DB::table('beds')->where('id', $bed)->value('status');
    }

    private function mid($user): string
    {
        return $this->membershipId($this->org, $user);
    }

    // ------------------------------------------------------------ wards, beds, admissions

    public function test_only_facility_managers_shape_wards_and_beds(): void
    {
        $this->as($this->doctor)->postJson('/api/v1/wards', ['facility_id' => $this->f1->id, 'name' => 'X', 'type' => 'general'])->assertForbidden();
        $this->as($this->admin)->postJson('/api/v1/wards', ['facility_id' => $this->f1->id, 'name' => 'Male Medical', 'type' => 'general'])->assertStatus(422);
        $f1Manager = $this->member($this->org, 'Facility Manager', [$this->f1->id]);
        $this->as($f1Manager)->postJson('/api/v1/wards', ['facility_id' => $this->f2->id, 'name' => 'Elsewhere', 'type' => 'general'])->assertNotFound();   // works at F1 only
        $this->as($this->admin)->postJson("/api/v1/wards/{$this->ward}/beds", ['labels' => ['B1']])->assertStatus(422);
        $this->as($this->doctor)->postJson("/api/v1/wards/{$this->ward}/beds", ['labels' => ['B9']])->assertForbidden();
        $this->assertCount(3, $this->as($this->nurse)->getJson('/api/v1/beds')->assertOk()->json('data'));
        $this->as($this->member($this->org, 'Receptionist', [$this->f1->id]))->getJson('/api/v1/beds')->assertForbidden();
    }

    public function test_admitting_takes_the_bed_and_clinical_text_is_hidden_from_bed_managers(): void
    {
        $a = $this->admit($this->p1, $this->beds['B1'])->assertCreated()->assertJsonPath('data.status', 'admitted')->assertJsonPath('data.number', 'ADM-000001')->json('data');
        $this->assertSame('occupied', $this->bedStatus($this->beds['B1']));
        $this->assertArrayNotHasKey('active_key', $a);
        $this->assertSame('Severe malaria with dehydration', $this->as($this->nurse)->getJson("/api/v1/admissions/{$a['id']}")->assertOk()->json('data.reason'));
        $this->assertNull($this->as($this->admin)->getJson("/api/v1/admissions/{$a['id']}")->assertOk()->json('data.reason'));
        $this->assertStringNotContainsString('malaria', (string) DB::table('admissions')->value('reason'), 'Encrypted at rest.');
        $this->assertNotNull(AuditLog::query()->where('action', 'admission.viewed')->first());
        $this->assertEquals(['occupied' => 1, 'available' => 2], $this->as($this->nurse)->getJson('/api/v1/admissions/occupancy')->json("data.{$this->ward}"));
    }

    public function test_a_bed_cannot_be_double_booked_and_a_failed_admission_leaves_the_bed_free(): void
    {
        $this->admit($this->p1, $this->beds['B1'])->assertCreated();
        $this->admit($this->p2, $this->beds['B1'])->assertStatus(409)->assertJsonPath('error.code', 'bed_unavailable');

        // The same patient cannot hold two beds; the refused attempt must not leave B2 stuck as occupied.
        $this->admit($this->p1, $this->beds['B2'])->assertStatus(409)->assertJsonPath('error.code', 'already_admitted');
        $this->assertSame('available', $this->bedStatus($this->beds['B2']));
        $this->admit($this->p2, $this->beds['B2'])->assertCreated();
        $this->admit($this->makePatient($this->org, $this->f1), $this->beds['B3'], ['attending_membership_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_staff');
        $this->assertSame('available', $this->bedStatus($this->beds['B3']));
        $this->admit($this->makePatient($this->org, $this->f1), $this->beds['B3'], ['source' => 'emergency'])->assertStatus(422);   // ED admissions come from the ED
    }

    public function test_transfer_and_discharge_move_beds_through_cleaning_and_keep_history(): void
    {
        $id = $this->admit($this->p1, $this->beds['B1'])->json('data.id');
        $this->admit($this->p2, $this->beds['B2'])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$id}/transfer", ['bed_id' => $this->beds['B1']])->assertStatus(422)->assertJsonPath('error.code', 'same_bed');
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$id}/transfer", ['bed_id' => $this->beds['B2']])->assertStatus(409);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$id}/transfer", ['bed_id' => $this->beds['B3']])->assertOk()->assertJsonPath('data.bed_id', $this->beds['B3']);
        $this->assertSame('cleaning', $this->bedStatus($this->beds['B1']));
        $this->assertSame('occupied', $this->bedStatus($this->beds['B3']));

        $this->as($this->nurse)->postJson("/api/v1/admissions/{$id}/discharge", ['type' => 'bogus'])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$id}/discharge", ['type' => 'discharged', 'summary' => 'Recovered, review in 2 weeks'])->assertOk()->assertJsonPath('data.status', 'discharged');
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$id}/discharge", ['type' => 'discharged'])->assertStatus(409);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$id}/transfer", ['bed_id' => $this->beds['B1']])->assertStatus(409);
        $this->assertSame('cleaning', $this->bedStatus($this->beds['B3']));

        $events = $this->as($this->nurse)->getJson("/api/v1/admissions/{$id}")->json('data.bed_history');
        $this->assertSame(['assigned', 'vacated', 'assigned', 'vacated'], array_column($events, 'event'));
        try {
            DB::table('bed_events')->update(['event' => 'assigned']);
            $this->fail('bed history accepted an UPDATE');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
        // The patient may be admitted again once discharged.
        $this->as($this->admin)->postJson("/api/v1/beds/{$this->beds['B1']}/status", ['status' => 'available'])->assertOk();
        $this->admit($this->p1, $this->beds['B1'])->assertCreated();
    }

    public function test_bed_housekeeping_rules(): void
    {
        $adm = $this->admit($this->p1, $this->beds['B1'])->assertCreated()->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/beds/{$this->beds['B1']}/status", ['status' => 'available'])->assertStatus(409)->assertJsonPath('error.code', 'invalid_bed_transition');
        $this->as($this->admin)->postJson("/api/v1/beds/{$this->beds['B2']}/status", ['status' => 'out_of_service'])->assertStatus(422);
        $this->as($this->admin)->postJson("/api/v1/beds/{$this->beds['B2']}/status", ['status' => 'out_of_service', 'note' => 'Broken rail'])->assertOk();
        $this->admit($this->p2, $this->beds['B2'])->assertStatus(409);
        $this->as($this->admin)->postJson("/api/v1/beds/{$this->beds['B2']}/status", ['status' => 'available'])->assertOk();
        $this->as($this->member($this->org, 'Cashier', [$this->f1->id]))->postJson("/api/v1/beds/{$this->beds['B2']}/status", ['status' => 'cleaning'])->assertForbidden();
        $this->as($this->admin)->patchJson("/api/v1/wards/{$this->ward}", ['is_active' => false])->assertStatus(409);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/discharge", ['type' => 'discharged'])->assertOk();
        $this->as($this->admin)->patchJson("/api/v1/wards/{$this->ward}", ['is_active' => false])->assertOk();
        $this->admit($this->p2, $this->beds['B3'])->assertStatus(422)->assertJsonPath('error.code', 'ward_inactive');
    }

    public function test_a_ward_shows_every_bed_with_the_patient_in_it(): void
    {
        $doctor = $this->mid($this->doctor);
        $id = $this->admit($this->p1, $this->beds['B2'], ['attending_membership_id' => $doctor])->json('data.id');
        $this->as($this->admin)->postJson("/api/v1/beds/{$this->beds['B3']}/status", ['status' => 'out_of_service', 'note' => 'Broken rail'])->assertOk();
        $ward = $this->as($this->nurse)->getJson("/api/v1/wards/{$this->ward}")->assertOk()->assertJsonPath('data.name', 'Male Medical')->json('data');

        $this->assertSame(['B1', 'B2', 'B3'], array_column($ward['beds'], 'label'));
        $this->assertSame(['available', 'occupied', 'out_of_service'], array_column($ward['beds'], 'status'));
        $this->assertNull($ward['beds'][0]['admission']);
        $this->assertSame('Broken rail', $ward['beds'][2]['status_note']);
        $stay = $ward['beds'][1]['admission'];
        $this->assertSame([$id, 'Male Medical', 'B2', $this->doctor->name], [$stay['id'], $stay['ward_name'], $stay['bed_label'], $stay['attending_name']]);
        $this->assertSame(['id' => $this->p1->id, 'mrn' => $this->p1->mrn, 'name' => $this->p1->fullName(), 'date_of_birth' => $this->p1->date_of_birth->toDateString(), 'sex' => $this->p1->sex], $stay['patient']);
        // A board stays open on a desk: why someone is here is read on their own page, where reading it is recorded.
        $this->assertSame([], array_intersect(['active_key', 'reason', 'discharge_summary'], array_keys($stay)));

        // Another facility sees nothing; other roles are refused.
        $this->as($this->admin)->getJson("/api/v1/wards/{$this->ward}")->assertOk()->assertJsonPath('data.beds.1.admission.patient.name', $this->p1->fullName());
        $this->as($this->member($this->org, 'Facility Manager', [$this->f1->id]))->getJson("/api/v1/wards/{$this->ward}")->assertOk()
            ->assertJsonPath('data.beds.1.status', 'occupied')->assertJsonPath('data.beds.1.admission.patient', null);
        $this->as($this->member($this->org, 'Nurse', [$this->f2->id]))->getJson("/api/v1/wards/{$this->ward}")->assertNotFound();
        $this->as($this->member($this->org, 'Cashier', [$this->f1->id]))->getJson("/api/v1/wards/{$this->ward}")->assertForbidden();
        $other = $this->makeOrg('Ward Peeking Org', 'professional');
        $this->actingAsMember($this->member($other, 'Nurse', [$this->makeFacility($other, 'X')->id]), $other)->getJson("/api/v1/wards/{$this->ward}")->assertNotFound();

        // Gone home: the bed is empty again, and the stay says by name who did what and where.
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$id}/transfer", ['bed_id' => $this->beds['B1']])->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/admissions/{$id}/discharge", ['type' => 'discharged', 'summary' => 'Well'])->assertOk();
        $this->assertSame([null, null, null], array_column($this->as($this->nurse)->getJson("/api/v1/wards/{$this->ward}")->json('data.beds'), 'admission'));
        $end = $this->as($this->nurse)->getJson("/api/v1/admissions/{$id}")->assertOk()->assertJsonPath('data.admitted_by_name', $this->nurse->name)->assertJsonPath('data.discharged_by_name', $this->doctor->name)->json('data');
        $this->assertSame([['B2', 'assigned', $this->nurse->name], ['B2', 'vacated', $this->nurse->name], ['B1', 'assigned', $this->nurse->name], ['B1', 'vacated', $this->doctor->name]],
            array_map(fn ($e) => [$e['bed_label'], $e['event'], $e['by']], $end['bed_history']));
        $this->assertSame(['Male Medical'], array_values(array_unique(array_column($end['bed_history'], 'ward_name'))));
        $this->assertSame('Male Medical', $this->as($this->nurse)->getJson("/api/v1/admissions?patient_id={$this->p1->id}")->json('data.0.ward_name'));
    }

    public function test_the_responsible_doctor_is_chosen_from_doctors_at_that_facility(): void
    {
        $away = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $list = $this->as($this->doctor)->getJson("/api/v1/admissions/attending?facility_id={$this->f1->id}")->assertOk()->json('data');
        $ids = array_column($list, 'membership_id');
        $this->assertSame([], array_diff([$this->mid($this->doctor), $this->mid($this->surgeon), $this->mid($this->anaesthetist)], $ids));
        $this->assertSame([], array_intersect([$this->mid($away), $this->mid($this->nurse), $this->mid($this->admin), $this->mid($this->hr)], $ids), 'Not someone from elsewhere, and nobody who cannot sign for a patient.');
        $this->assertSame([$this->mid($this->doctor)], array_column(array_filter($list, fn ($d) => $d['is_you']), 'membership_id'));
        $this->assertSame(['membership_id', 'name', 'is_you'], array_keys($list[0]), 'Nothing but a name.');
        $this->as($this->doctor)->getJson("/api/v1/admissions/attending?facility_id={$this->f2->id}")->assertNotFound();
        $this->as($this->member($this->org, 'Receptionist', [$this->f1->id]))->getJson("/api/v1/admissions/attending?facility_id={$this->f1->id}")->assertForbidden();
    }

    public function test_admissions_respect_facility_and_tenant_boundaries(): void
    {
        $id = $this->admit($this->p1, $this->beds['B1'])->json('data.id');
        $f2Nurse = $this->member($this->org, 'Nurse', [$this->f2->id]);
        $this->as($f2Nurse)->getJson("/api/v1/admissions/{$id}")->assertNotFound();
        $this->assertSame([], $this->as($f2Nurse)->getJson('/api/v1/admissions')->json('data'));
        $this->as($f2Nurse)->postJson("/api/v1/admissions/{$id}/discharge", ['type' => 'discharged'])->assertNotFound();
        $this->admit($this->p2, $this->beds['B2'], [], $f2Nurse)->assertNotFound();

        $b = $this->makeOrg('Other Ops Org', 'professional');
        $bf = $this->makeFacility($b, 'B1');
        $bNurse = $this->member($b, 'Nurse', [$bf->id]);
        $this->actingAsMember($bNurse, $b)->getJson("/api/v1/admissions/{$id}")->assertNotFound();
        $this->assertSame([], $this->actingAsMember($bNurse, $b)->getJson('/api/v1/wards')->json('data'));
        $this->actingAsMember($bNurse, $b)->postJson('/api/v1/admissions', ['patient_id' => $this->p2->id, 'bed_id' => $this->beds['B2'], 'source' => 'direct', 'reason' => 'Cross tenant attempt'])->assertStatus(422);
    }

    // ------------------------------------------------------------ emergency

    private function visit(array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->nurse)->postJson('/api/v1/emergency/visits', array_merge(['facility_id' => $this->f1->id, 'arrival_mode' => 'ambulance', 'temp_label' => 'Unknown adult male, road accident', 'complaint' => 'Head injury, unresponsive'], $extra));
    }

    public function test_an_unknown_patient_is_registered_triaged_and_ordered_by_urgency(): void
    {
        $this->visit(['temp_label' => null])->assertStatus(422)->assertJsonPath('error.code', 'identity_required');
        $walkIn = $this->visit(['arrival_mode' => 'walk_in', 'complaint' => 'Mild sore throat'])->assertCreated()->assertJsonPath('data.status', 'waiting_triage')->assertJsonPath('data.number', 'ED-000001')->json('data.id');
        $crash = $this->visit()->assertCreated()->json('data.id');
        $fresh = $this->visit(['arrival_mode' => 'walk_in', 'complaint' => 'Cough'])->assertCreated()->json('data.id');

        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$walkIn}/triage", ['category' => 'green', 'findings' => 'Stable, afebrile'])->assertOk()->assertJsonPath('data.status', 'waiting');
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$crash}/triage", ['category' => 'red', 'findings' => 'GCS 6, airway compromised'])->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$crash}/triage", ['category' => 'purple', 'findings' => 'x yz'])->assertStatus(422);

        $board = $this->as($this->nurse)->getJson('/api/v1/emergency/board')->assertOk()->json('data');
        $this->assertSame([$fresh, $crash, $walkIn], array_column($board, 'id'), 'Untriaged first (someone must look), then red before green.');
        $this->assertStringNotContainsString('airway', (string) DB::table('ed_triage_assessments')->orderByDesc('id')->value('findings'));
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$crash}/triage", ['category' => 'orange', 'findings' => 'GCS 9 after airway support'])->assertOk()->assertJsonPath('data.triage_category', 'orange');
        $show = $this->as($this->nurse)->getJson("/api/v1/emergency/visits/{$crash}")->json('data');
        $this->assertSame(['red', 'orange'], array_column($show['assessments'], 'category'));
        $this->assertSame('GCS 6, airway compromised', $show['assessments'][0]['findings']);
        $this->as($this->admin)->getJson("/api/v1/emergency/visits/{$crash}")->assertForbidden();   // triage is a clinical act
        try {
            DB::table('ed_triage_assessments')->delete();
            $this->fail('triage history accepted a DELETE');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function test_treatment_needs_triage_and_admission_needs_identity_and_a_bed(): void
    {
        $v = $this->visit()->json('data.id');
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$v}/start-treatment")->assertStatus(409)->assertJsonPath('error.code', 'triage_required');
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$v}/triage", ['category' => 'red', 'findings' => 'Unresponsive, pulse present'])->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$v}/start-treatment")->assertOk()->assertJsonPath('data.status', 'in_treatment')->assertJsonPath('data.clinician_membership_id', $this->mid($this->doctor));
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$v}/close", ['outcome' => 'lwbs'])->assertStatus(409)->assertJsonPath('error.code', 'already_in_treatment');

        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$v}/close", ['outcome' => 'admitted'])->assertStatus(422);   // bed required
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$v}/close", ['outcome' => 'admitted', 'bed_id' => $this->beds['B1']])->assertStatus(409)->assertJsonPath('error.code', 'identity_required');
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$v}/identify", ['patient_id' => $this->p1->id])->assertOk()->assertJsonPath('data.patient_id', $this->p1->id);
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$v}/identify", ['patient_id' => $this->p2->id])->assertStatus(409);

        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$v}/close", ['outcome' => 'admitted', 'bed_id' => $this->beds['B1'], 'reason' => 'Head injury, observation'])->assertOk()->assertJsonPath('data.status', 'admitted');
        $adm = $this->as($this->nurse)->getJson('/api/v1/admissions?status=admitted')->json('data.0');
        $this->assertSame('emergency', $adm['source']);
        $this->assertSame($v, $adm['ed_visit_id']);
        $this->assertSame('occupied', $this->bedStatus($this->beds['B1']));
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$v}/close", ['outcome' => 'discharged'])->assertStatus(409)->assertJsonPath('error.code', 'visit_closed');
    }

    public function test_a_failed_ed_admission_leaves_the_visit_open(): void
    {
        $this->admit($this->p2, $this->beds['B1'])->assertCreated();
        $v = $this->visit(['patient_id' => $this->p1->id])->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$v}/triage", ['category' => 'yellow', 'findings' => 'Abdominal pain'])->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$v}/close", ['outcome' => 'discharged'])->assertStatus(409)->assertJsonPath('error.code', 'treatment_required');
        $this->as($this->doctor)->postJson("/api/v1/emergency/visits/{$v}/start-treatment")->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$v}/close", ['outcome' => 'admitted', 'bed_id' => $this->beds['B1']])->assertStatus(409)->assertJsonPath('error.code', 'bed_unavailable');
        $this->assertSame('in_treatment', $this->as($this->nurse)->getJson("/api/v1/emergency/visits/{$v}")->json('data.status'));
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$v}/close", ['outcome' => 'discharged', 'note' => 'Settled, home'])->assertOk()->assertJsonPath('data.status', 'discharged');
        $w = $this->visit(['patient_id' => $this->p2->id])->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$w}/triage", ['category' => 'green', 'findings' => 'Minor sprain'])->assertOk();
        // Waiting without being seen is a valid outcome for a patient who was never treated.
        $this->as($this->nurse)->postJson("/api/v1/emergency/visits/{$w}/close", ['outcome' => 'lwbs', 'note' => 'Left after 3 hours'])->assertOk()->assertJsonPath('data.status', 'lwbs');
        $receptionist = $this->member($this->org, 'Receptionist', [$this->f1->id]);
        $this->as($receptionist)->getJson('/api/v1/emergency/board')->assertForbidden();
    }

    // ------------------------------------------------------------ theatre

    private function theatreId(string $name = 'Theatre 1'): string
    {
        return $this->as($this->admin)->postJson('/api/v1/theatres', ['facility_id' => $this->f1->id, 'name' => $name])->assertCreated()->json('data.id');
    }

    private function surgery(string $theatre, $patient, int $startHours, int $hours = 2, array $extra = [])
    {
        $start = now()->addDays(2)->startOfDay()->addHours($startHours);

        return $this->as($this->nurse)->postJson('/api/v1/surgical-cases', array_merge([
            'facility_id' => $this->f1->id, 'patient_id' => $patient->id, 'theatre_id' => $theatre, 'procedure_name' => 'Appendicectomy',
            'scheduled_start' => $start->toIso8601String(), 'scheduled_end' => $start->copy()->addHours($hours)->toIso8601String(),
            'surgeon_membership_id' => $this->mid($this->surgeon), 'anaesthetist_membership_id' => $this->mid($this->anaesthetist),
        ], $extra));
    }

    private function phase(string $case, string $phase, ?array $override = null, $user = null)
    {
        $items = ['sign_in' => ['identity_confirmed', 'site_marked', 'consent_confirmed', 'allergies_checked', 'anaesthesia_check_complete'],
            'time_out' => ['team_introduced', 'patient_procedure_site_confirmed', 'antibiotic_prophylaxis_considered', 'imaging_displayed_if_needed'],
            'sign_out' => ['procedure_recorded', 'counts_correct', 'specimens_labelled', 'recovery_concerns_stated']][$phase];

        return $this->as($user ?? $this->nurse)->postJson("/api/v1/surgical-cases/{$case}/checklist/{$phase}", ['items' => $override ?? array_fill_keys($items, true)]);
    }

    public function test_theatre_scheduling_refuses_clashes_for_room_surgeon_and_anaesthetist(): void
    {
        $t1 = $this->theatreId('Theatre 1');
        $t2 = $this->theatreId('Theatre 2');
        $this->as($this->doctor)->postJson('/api/v1/theatres', ['facility_id' => $this->f1->id, 'name' => 'X'])->assertForbidden();
        $this->surgery($t1, $this->p1, 9)->assertCreated()->assertJsonPath('data.status', 'scheduled');

        $this->surgery($t1, $this->p2, 10, 1, ['surgeon_membership_id' => $this->mid($this->doctor), 'anaesthetist_membership_id' => null])->assertStatus(409)->assertJsonPath('error.details.resource', 'theatre');
        $this->surgery($t2, $this->p2, 10, 1, ['anaesthetist_membership_id' => $this->mid($this->doctor)])->assertStatus(409)->assertJsonPath('error.details.resource', 'surgeon');
        $this->surgery($t2, $this->p2, 10, 1, ['surgeon_membership_id' => $this->mid($this->doctor)])->assertStatus(409)->assertJsonPath('error.details.resource', 'anaesthetist');
        $this->surgery($t2, $this->p2, 11, 1)->assertCreated();   // back to back is fine (09-11 then 11-12)
        $this->surgery($t2, $this->p2, 15, 1, ['anaesthetist_membership_id' => $this->mid($this->surgeon)])->assertStatus(422)->assertJsonPath('error.code', 'same_person');
        $this->surgery($t2, $this->p2, 15, 13)->assertStatus(422)->assertJsonPath('error.code', 'invalid_time');
        $this->surgery($t2, $this->p2, 15, 1, ['surgeon_membership_id' => $this->mid($this->hr)])->assertCreated();   // any active staff member at the facility
        $other = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $this->surgery($t2, $this->p2, 18, 1, ['surgeon_membership_id' => $this->mid($other)])->assertStatus(422)->assertJsonPath('error.code', 'invalid_staff');
    }

    public function test_surgery_cannot_start_without_consent_and_the_safety_checklist(): void
    {
        $case = $this->surgery($this->theatreId(), $this->p1, 9)->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/start")->assertStatus(409)->assertJsonPath('error.code', 'checklist_required');
        $this->phase($case, 'sign_in')->assertStatus(409)->assertJsonPath('error.code', 'consent_required');
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/consent")->assertOk()->assertJsonPath('data.consent_confirmed', true);
        $this->phase($case, 'time_out')->assertStatus(409)->assertJsonPath('error.code', 'checklist_order');
        $this->phase($case, 'sign_in', ['identity_confirmed' => true, 'site_marked' => false])->assertStatus(422)->assertJsonPath('error.code', 'checklist_incomplete')
            ->assertJsonPath('error.details.missing.0', 'site_marked');
        $this->phase($case, 'sign_in')->assertCreated();
        $this->phase($case, 'sign_in')->assertStatus(409)->assertJsonPath('error.code', 'checklist_done');
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/start")->assertStatus(409);
        $this->phase($case, 'sign_out')->assertStatus(409);          // only while the operation is in progress
        $this->phase($case, 'time_out')->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/start")->assertOk()->assertJsonPath('data.status', 'in_progress');

        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/complete")->assertStatus(409)->assertJsonPath('error.code', 'checklist_required');
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/cancel", ['reason' => 'Changed our mind'])->assertStatus(409);
        $this->phase($case, 'sign_out', ['procedure_recorded' => true, 'counts_correct' => false, 'specimens_labelled' => true, 'recovery_concerns_stated' => true])->assertStatus(422);
        $this->phase($case, 'sign_out')->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/complete")->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertCount(3, $this->as($this->nurse)->getJson("/api/v1/surgical-cases/{$case}")->json('data.checklists'));
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/start")->assertStatus(409);
        try {
            DB::table('case_checklists')->update(['phase' => 'sign_in']);
            $this->fail('checklists accepted an UPDATE');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function test_cancelling_frees_the_slot_and_hides_surgical_notes_from_administrators(): void
    {
        $t = $this->theatreId();
        $case = $this->surgery($t, $this->p1, 9, 2, ['notes' => 'Known difficult airway'])->assertCreated()->json('data.id');
        $this->assertSame('Known difficult airway', $this->as($this->nurse)->getJson("/api/v1/surgical-cases/{$case}")->json('data.notes'));
        $this->as($this->admin)->getJson("/api/v1/surgical-cases/{$case}")->assertForbidden();   // administrators do not run the checklist or read the case
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/cancel", ['reason' => 'x'])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/cancel", ['reason' => 'Patient not fasted'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->surgery($t, $this->p2, 9)->assertCreated();
        $f2Nurse = $this->member($this->org, 'Nurse', [$this->f2->id]);
        $this->as($f2Nurse)->getJson("/api/v1/surgical-cases/{$case}")->assertNotFound();
        $this->as($this->member($this->org, 'Cashier', [$this->f1->id]))->getJson('/api/v1/surgical-cases')->assertForbidden();
    }

    // ------------------------------------------------------------ HR

    public function test_staff_profiles_hold_encrypted_licences_and_flag_expiry(): void
    {
        $m = $this->mid($this->doctor);
        $this->as($this->doctor)->putJson("/api/v1/hr/staff/{$m}/profile", ['job_title' => 'Consultant', 'employment_type' => 'permanent'])->assertForbidden();
        $this->as($this->hr)->putJson("/api/v1/hr/staff/{$m}/profile", ['job_title' => 'Consultant', 'employment_type' => 'permanent', 'licence_body' => 'MDCN', 'licence_number' => 'MDCN-123456', 'licence_expires_on' => now()->addDays(20)->format('Y-m-d')])->assertCreated();
        $this->as($this->hr)->putJson("/api/v1/hr/staff/{$m}/profile", ['job_title' => 'Senior Consultant', 'employment_type' => 'permanent', 'licence_expires_on' => now()->addDays(20)->format('Y-m-d')])->assertOk();
        $other = $this->mid($this->nurse);
        $this->as($this->hr)->putJson("/api/v1/hr/staff/{$other}/profile", ['job_title' => 'Nurse', 'employment_type' => 'contract', 'licence_expires_on' => now()->subDay()->format('Y-m-d')])->assertCreated();
        $this->assertStringNotContainsString('MDCN-123456', (string) DB::table('staff_profiles')->value('licence_number'));
        $this->assertSame(2, DB::table('staff_profiles')->count());

        $expiring = $this->as($this->hr)->getJson('/api/v1/hr/staff?licence_expiring_within_days=30')->assertOk()->json('data');
        $this->assertCount(2, $expiring);
        $this->assertSame([true], array_values(array_unique(array_column(array_filter($expiring, fn ($p) => $p['job_title'] === 'Nurse'), 'licence_expired'))));
        $soon = $this->as($this->hr)->getJson('/api/v1/hr/staff?licence_expiring_within_days=5')->json('data');
        $this->assertSame(['Nurse'], array_column($soon, 'job_title'), 'Only the already-expired licence is within 5 days.');

        // HR at F1 cannot touch staff who only work at F2.
        $f2Doctor = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $this->as($this->hr)->putJson('/api/v1/hr/staff/'.$this->mid($f2Doctor).'/profile', ['job_title' => 'X', 'employment_type' => 'permanent'])->assertNotFound();
    }

    public function test_rosters_refuse_overlaps_and_shifts_on_approved_leave(): void
    {
        $m = $this->mid($this->nurse);
        $day = now()->addDays(10)->startOfDay();
        $shift = fn ($h, $len = 8) => $this->as($this->hr)->postJson('/api/v1/hr/shifts', ['facility_id' => $this->f1->id, 'membership_id' => $m, 'kind' => 'day',
            'starts_at' => $day->copy()->addHours($h)->toIso8601String(), 'ends_at' => $day->copy()->addHours($h + $len)->toIso8601String()]);
        $shift(7)->assertCreated();
        $shift(14)->assertStatus(409)->assertJsonPath('error.code', 'shift_overlap');
        $shift(15)->assertCreated();                                 // 07-15 then 15-23 is allowed
        $shift(20, 30)->assertStatus(422);

        $other = $this->mid($this->doctor);
        $this->as($this->hr)->postJson('/api/v1/hr/shifts', ['facility_id' => $this->f2->id, 'membership_id' => $other, 'kind' => 'day', 'starts_at' => $day->toIso8601String(), 'ends_at' => $day->copy()->addHours(8)->toIso8601String()])->assertNotFound();
        $this->as($this->nurse)->postJson('/api/v1/hr/shifts', ['facility_id' => $this->f1->id, 'membership_id' => $m, 'kind' => 'day', 'starts_at' => $day->toIso8601String(), 'ends_at' => $day->copy()->addHours(8)->toIso8601String()])->assertForbidden();

        $leave = $this->as($this->doctor)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => $day->copy()->addDays(3)->format('Y-m-d'), 'ends_on' => $day->copy()->addDays(5)->format('Y-m-d')])->assertCreated()->json('data.id');
        $d = $this->as($this->hr)->postJson("/api/v1/hr/leave-requests/{$leave}/decision", ['decision' => 'approve'])->assertOk();
        $this->assertSame(0, $d->json('clashing_shifts'));
        $this->as($this->hr)->postJson('/api/v1/hr/shifts', ['facility_id' => $this->f1->id, 'membership_id' => $other, 'kind' => 'day', 'starts_at' => $day->copy()->addDays(4)->toIso8601String(), 'ends_at' => $day->copy()->addDays(4)->addHours(8)->toIso8601String()])
            ->assertStatus(409)->assertJsonPath('error.code', 'on_leave');
        $this->assertCount(2, $this->as($this->nurse)->getJson('/api/v1/my/shifts')->json('data'));
    }

    public function test_leave_overlap_self_approval_and_cancellation(): void
    {
        $day = now()->addDays(5)->startOfDay();
        $req = fn ($user, $from, $to) => $this->as($user)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => $day->copy()->addDays($from)->format('Y-m-d'), 'ends_on' => $day->copy()->addDays($to)->format('Y-m-d')]);
        $req($this->nurse, 0, 0)->assertCreated();
        $id = $req($this->nurse, 3, 6)->assertCreated()->json('data.id');
        $req($this->nurse, 5, 8)->assertStatus(409)->assertJsonPath('error.code', 'leave_overlap');
        $this->as($this->nurse)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => now()->subDay()->format('Y-m-d'), 'ends_on' => now()->format('Y-m-d')])->assertStatus(422);
        $this->as($this->nurse)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => $day->format('Y-m-d'), 'ends_on' => $day->copy()->subDay()->format('Y-m-d')])->assertStatus(422);

        $this->as($this->nurse)->postJson("/api/v1/hr/leave-requests/{$id}/decision", ['decision' => 'approve'])->assertForbidden();
        // An HR officer who asks for leave cannot approve it.
        $own = $req($this->hr, 20, 21)->json('data.id');
        $this->as($this->hr)->postJson("/api/v1/hr/leave-requests/{$own}/decision", ['decision' => 'approve'])->assertStatus(403)->assertJsonPath('error.code', 'self_approval');
        $this->as($this->hr)->postJson("/api/v1/hr/leave-requests/{$id}/decision", ['decision' => 'reject', 'note' => 'Short staffed that week'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->as($this->hr)->postJson("/api/v1/hr/leave-requests/{$id}/decision", ['decision' => 'approve'])->assertStatus(409);
        $this->as($this->nurse)->postJson("/api/v1/my/leave/{$id}/cancel")->assertStatus(409);
        $mine = $req($this->nurse, 30, 31)->json('data.id');
        $this->as($this->doctor)->postJson("/api/v1/my/leave/{$mine}/cancel")->assertNotFound();           // someone else's request
        $this->as($this->nurse)->postJson("/api/v1/my/leave/{$mine}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $req($this->nurse, 30, 31)->assertCreated();                // the cancelled period is free again
        $this->assertCount(4, $this->as($this->nurse)->getJson('/api/v1/my/leave')->json('data'));
    }

    public function test_an_approved_leave_reports_shifts_that_now_clash(): void
    {
        $m = $this->mid($this->nurse);
        $day = now()->addDays(6)->startOfDay();
        $this->as($this->hr)->postJson('/api/v1/hr/shifts', ['facility_id' => $this->f1->id, 'membership_id' => $m, 'kind' => 'night', 'starts_at' => $day->copy()->addHours(20)->toIso8601String(), 'ends_at' => $day->copy()->addHours(30)->toIso8601String()])->assertCreated();
        $leave = $this->as($this->nurse)->postJson('/api/v1/my/leave', ['type' => 'sick', 'starts_on' => $day->format('Y-m-d'), 'ends_on' => $day->format('Y-m-d')])->json('data.id');
        $this->as($this->hr)->postJson("/api/v1/hr/leave-requests/{$leave}/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('clashing_shifts', 1);
    }

    public function test_clocking_in_and_out_alternates_and_stays_at_your_facilities(): void
    {
        $in = fn ($u, $f = null, $e = 'in') => $this->as($u)->postJson('/api/v1/my/attendance', ['facility_id' => ($f ?? $this->f1)->id, 'event' => $e]);
        $in($this->nurse, null, 'out')->assertStatus(409)->assertJsonPath('error.code', 'not_clocked_in');
        $in($this->nurse)->assertCreated();
        $in($this->nurse)->assertStatus(409)->assertJsonPath('error.code', 'already_clocked_in');
        $in($this->nurse, $this->f2)->assertStatus(422);
        $in($this->nurse, null, 'out')->assertCreated();
        $in($this->doctor, $this->f2)->assertStatus(422)->assertJsonPath('error.code', 'invalid_facility');
        $this->assertCount(2, $this->as($this->hr)->getJson('/api/v1/hr/attendance?membership_id='.$this->mid($this->nurse))->json('data'));
        $this->as($this->nurse)->getJson('/api/v1/hr/attendance')->assertForbidden();
        try {
            DB::table('attendance_events')->delete();
            $this->fail('attendance accepted a DELETE');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function test_modules_are_gated_by_plan(): void
    {
        $starter = $this->makeOrg('Starter Ops', 'starter');
        $f = $this->makeFacility($starter, 'S1');
        $nurse = $this->member($starter, 'Nurse', [$f->id]);
        foreach (['/api/v1/wards', '/api/v1/emergency/board', '/api/v1/theatres', '/api/v1/my/shifts'] as $url) {
            $this->assertNotSame(200, $this->actingAsMember($nurse, $starter)->getJson($url)->status(), $url);
        }
    }

    // ------------------------------------------------------------ independent-review regressions

    public function test_a_person_cannot_be_surgeon_and_anaesthetist_in_overlapping_cases_and_patients_cannot_be_double_booked(): void
    {
        $t1 = $this->theatreId('Theatre 1');
        $t2 = $this->theatreId('Theatre 2');
        $this->surgery($t1, $this->p1, 9)->assertCreated();
        // The anaesthetist of the first case cannot be the SURGEON of an overlapping case elsewhere.
        $this->surgery($t2, $this->p2, 10, 1, ['surgeon_membership_id' => $this->mid($this->anaesthetist), 'anaesthetist_membership_id' => null])->assertStatus(409)->assertJsonPath('error.details.resource', 'surgeon');
        // The same patient in two theatres at once.
        $this->surgery($t2, $this->p1, 10, 1, ['surgeon_membership_id' => $this->mid($this->doctor), 'anaesthetist_membership_id' => $this->mid($this->hr)])->assertStatus(409)->assertJsonPath('error.details.resource', 'patient');
    }

    public function test_staff_on_approved_leave_cannot_be_booked_for_theatre(): void
    {
        $day = now()->addDays(2)->startOfDay();
        $leave = $this->as($this->surgeon)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => $day->format('Y-m-d'), 'ends_on' => $day->format('Y-m-d')])->assertCreated()->json('data.id');
        $this->as($this->hr)->postJson("/api/v1/hr/leave-requests/{$leave}/decision", ['decision' => 'approve'])->assertOk();
        $this->surgery($this->theatreId(), $this->p1, 9)->assertStatus(409)->assertJsonPath('error.code', 'on_leave');
    }

    public function test_only_one_operation_can_be_live_in_a_theatre_and_consent_records_who_confirmed_it(): void
    {
        $t = $this->theatreId();
        $a = $this->surgery($t, $this->p1, 9, 2)->json('data.id');
        $b = $this->surgery($t, $this->p2, 12, 2, ['surgeon_membership_id' => $this->mid($this->doctor), 'anaesthetist_membership_id' => $this->mid($this->hr)])->json('data.id');
        foreach ([$a, $b] as $case) {
            $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$case}/consent")->assertOk();
            $this->phase($case, 'sign_in')->assertCreated();
            $this->phase($case, 'time_out')->assertCreated();
        }
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$a}/start")->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$b}/start")->assertStatus(409)->assertJsonPath('error.code', 'theatre_busy');
        $row = DB::table('surgical_cases')->where('id', $a)->first();
        $this->assertSame($this->nurse->id, (int) $row->consent_confirmed_by);
        $this->assertNotNull($row->consent_confirmed_at);
    }

    public function test_an_admission_can_only_link_the_patients_own_encounter(): void
    {
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->p2->id, 'facility_id' => $this->f1->id])->assertCreated()->json('data.id');
        $this->admit($this->p1, $this->beds['B1'], ['encounter_id' => $enc])->assertStatus(422)->assertJsonPath('error.code', 'encounter_mismatch');
        $this->assertSame('available', $this->bedStatus($this->beds['B1']));
        $this->admit($this->p2, $this->beds['B1'], ['encounter_id' => $enc])->assertCreated()->assertJsonPath('data.encounter_id', $enc);
    }

    public function test_ward_edits_collisions_and_closing_are_handled(): void
    {
        $other = $this->as($this->admin)->postJson('/api/v1/wards', ['facility_id' => $this->f1->id, 'name' => 'Female Medical', 'type' => 'general'])->assertCreated()->json('data.id');
        $this->as($this->admin)->patchJson("/api/v1/wards/{$other}", ['name' => 'Male Medical'])->assertStatus(422);
        $this->as($this->admin)->postJson("/api/v1/wards/{$other}/beds", ['labels' => ['N1', 'N2', 'N1']])->assertStatus(422);
        $this->assertSame(0, DB::table('beds')->where('ward_id', $other)->count());
        $this->admit($this->p1, $this->beds['B1'])->assertCreated();
        $this->as($this->admin)->patchJson("/api/v1/wards/{$this->ward}", ['is_active' => false])->assertStatus(409);
        $this->as($this->member($this->org, 'Facility Manager', [$this->f1->id]))->getJson('/api/v1/wards')->assertOk();
    }

    public function test_dates_beyond_the_database_range_are_rejected_not_500(): void
    {
        $this->as($this->hr)->postJson('/api/v1/hr/shifts', ['facility_id' => $this->f1->id, 'membership_id' => $this->mid($this->nurse), 'kind' => 'day', 'starts_at' => '2040-01-01T08:00:00Z', 'ends_at' => '2040-01-01T16:00:00Z'])->assertStatus(422);
        $this->surgery($this->theatreId(), $this->p1, 9, 2, ['scheduled_start' => '2040-01-01T08:00:00Z', 'scheduled_end' => '2040-01-01T10:00:00Z'])->assertStatus(422);
        $this->as($this->nurse)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => '2041-01-01', 'ends_on' => '2041-01-02'])->assertStatus(422);
    }
}
