<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Operations\Models\Bed;
use App\Modules\Operations\Models\Ward;
use App\Modules\Operations\Services\AdmissionService;
use App\Modules\Radiology\Models\ImagingRequest;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class RadiologyTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $doctor;

    private $radiologist;

    private $radiologistB;

    private $woman;     // 30, female

    private $man;

    private string $xray;

    private string $ultrasound;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Imaging Org', 'professional');   // includes the radiology module
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->radiologist = $this->member($this->org, 'Radiologist', [$this->f1->id]);
        $this->radiologistB = $this->member($this->org, 'Radiologist', [$this->f1->id]);
        $this->woman = $this->makePatient($this->org, $this->f1, ['sex' => 'female', 'date_of_birth' => now()->subYears(30)->format('Y-m-d')]);
        $this->man = $this->makePatient($this->org, $this->f1, ['sex' => 'male', 'date_of_birth' => now()->subYears(45)->format('Y-m-d')]);

        $this->xray = $this->as($this->radiologist)->postJson('/api/v1/imaging-services', ['code' => 'CXR', 'name' => 'Chest X-ray (PA)', 'modality' => 'xray', 'body_part' => 'chest', 'price_minor' => 800000])->assertCreated()->json('data.id');
        $this->ultrasound = $this->as($this->radiologist)->postJson('/api/v1/imaging-services', ['code' => 'USP', 'name' => 'Pelvic ultrasound', 'modality' => 'ultrasound'])->json('data.id');
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function order($patient, ?string $service = null, array $extra = [])
    {
        return $this->as($this->doctor)->postJson('/api/v1/imaging-requests', array_merge([
            'patient_id' => $patient->id, 'facility_id' => $this->f1->id, 'service_id' => $service ?? $this->xray, 'external_requester' => 'Dr. Okon, Referral Clinic',
            'clinical_indication' => 'Persistent cough for three weeks, query consolidation',
        ], $extra));
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** Request -> study started and completed. Returns [requestId, studyId]. */
    private function performed($patient = null): array
    {
        $req = $this->order($patient ?? $this->man)->assertCreated()->json('data.id');
        $study = $this->as($this->radiologist)->postJson("/api/v1/imaging-requests/{$req}/start-study", ['dicom_study_uid' => '1.2.840.113619.2.55.3'])->assertCreated()->json('data.id');
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/complete")->assertOk();

        return [$req, $study];
    }

    // ------------------------------------------------------------ catalogue and requests

    public function test_the_service_catalogue_is_managed_by_radiology_and_listed_for_clinicians(): void
    {
        $this->as($this->doctor)->postJson('/api/v1/imaging-services', ['code' => 'X', 'name' => 'X', 'modality' => 'xray'])->assertForbidden();
        $this->as($this->radiologist)->postJson('/api/v1/imaging-services', ['code' => 'CXR', 'name' => 'Dup', 'modality' => 'xray'])->assertStatus(422);
        $this->as($this->radiologist)->postJson('/api/v1/imaging-services', ['code' => 'Q', 'name' => 'Q', 'modality' => 'teleportation'])->assertStatus(422);
        $this->as($this->radiologist)->patchJson("/api/v1/imaging-services/{$this->ultrasound}", ['is_active' => false])->assertOk();

        $names = collect($this->as($this->doctor)->getJson('/api/v1/imaging-services')->assertOk()->json('data'))->pluck('code')->all();
        $this->assertSame(['CXR'], $names, 'Clinicians only see active services.');
        $this->as($this->member($this->org, 'Receptionist', [$this->f1->id]))->getJson('/api/v1/imaging-services')->assertForbidden();
    }

    public function test_a_clinical_indication_is_required_and_encrypted(): void
    {
        $this->order($this->man, null, ['clinical_indication' => 'x'])->assertStatus(422);
        $id = $this->order($this->man)->assertCreated()->assertJsonPath('data.service_name', 'Chest X-ray (PA)')->json('data.id');

        $this->assertStringNotContainsString('consolidation', (string) DB::table('imaging_requests')->where('id', $id)->value('clinical_indication'));
        $this->assertSame(800000, (int) DB::table('imaging_requests')->where('id', $id)->value('price_minor'));
    }

    public function test_pregnancy_acknowledgement_is_required_for_ionising_imaging_of_women_of_childbearing_age(): void
    {
        $this->order($this->woman)->assertStatus(422)->assertJsonPath('error.code', 'pregnancy_check_required');
        $this->order($this->woman, null, ['pregnancy_checked' => true])->assertCreated();
        $this->order($this->man)->assertCreated();                                       // not applicable
    }

    public function test_non_ionising_imaging_needs_no_pregnancy_acknowledgement(): void
    {
        $this->order($this->woman, $this->ultrasound)->assertCreated();
        $girl = $this->makePatient($this->org, $this->f1, ['sex' => 'female', 'date_of_birth' => now()->subYears(8)->format('Y-m-d')]);
        $this->order($girl)->assertCreated();                                            // 8 years old: outside the 12-55 window
    }

    public function test_requests_via_an_encounter_use_the_encounters_facility(): void
    {
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->man->id, 'facility_id' => $this->f1->id])->json('data.id');
        $this->as($this->doctor)->postJson('/api/v1/imaging-requests', ['patient_id' => $this->man->id, 'service_id' => $this->xray, 'encounter_id' => $enc,
            'clinical_indication' => 'Chest pain, rule out pneumothorax'])->assertCreated()->assertJsonPath('data.facility_id', $this->f1->id);

        $this->as($this->doctor)->postJson('/api/v1/imaging-requests', ['patient_id' => $this->woman->id, 'service_id' => $this->xray, 'encounter_id' => $enc,
            'clinical_indication' => 'Wrong patient for this encounter', 'pregnancy_checked' => true])->assertStatus(422);
        $this->as($this->doctor)->postJson('/api/v1/imaging-requests', ['patient_id' => $this->man->id, 'service_id' => $this->xray,
            'clinical_indication' => 'No encounter and no requester given'])->assertStatus(422);
    }

    // ------------------------------------------------------------ workflow

    public function test_schedule_start_and_complete_a_study(): void
    {
        $req = $this->order($this->man)->json('data.id');

        $this->as($this->radiologist)->postJson("/api/v1/imaging-requests/{$req}/schedule", ['scheduled_at' => now()->subDay()->toIso8601String()])->assertStatus(422);
        $this->as($this->radiologist)->postJson("/api/v1/imaging-requests/{$req}/schedule", ['scheduled_at' => now()->addDay()->toIso8601String()])->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->as($this->doctor)->postJson("/api/v1/imaging-requests/{$req}/start-study")->assertForbidden();

        $study = $this->as($this->radiologist)->postJson("/api/v1/imaging-requests/{$req}/start-study", ['dicom_study_uid' => 'not a uid'])->assertStatus(422);
        $study = $this->as($this->radiologist)->postJson("/api/v1/imaging-requests/{$req}/start-study", ['dicom_study_uid' => '1.2.840.1'])->assertCreated()->json('data.id');
        $this->as($this->radiologist)->postJson("/api/v1/imaging-requests/{$req}/start-study")->assertStatus(409);
        $this->as($this->radiologist)->postJson("/api/v1/imaging-requests/{$req}/cancel", ['reason' => 'too late'])->assertStatus(409);
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/complete")->assertOk();
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/complete")->assertStatus(409);
        $this->assertSame('performed', DB::table('imaging_requests')->where('id', $req)->value('status'));
    }

    public function test_unstarted_requests_can_be_cancelled(): void
    {
        $req = $this->order($this->man)->json('data.id');
        $this->as($this->doctor)->postJson("/api/v1/imaging-requests/{$req}/cancel", ['reason' => 'Ordered in error'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->as($this->radiologist)->postJson("/api/v1/imaging-requests/{$req}/start-study")->assertStatus(409);
    }

    public function test_the_worklist_puts_stat_first(): void
    {
        $routine = $this->order($this->man)->json('data.id');
        $stat = $this->order($this->man, null, ['priority' => 'stat'])->json('data.id');

        $ids = collect($this->as($this->radiologist)->getJson('/api/v1/imaging-requests')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$stat, $routine], $ids);
    }

    // ------------------------------------------------------------ files

    public function test_files_are_content_checked_private_and_withheld_from_clinicians_until_a_final_report(): void
    {
        [$req, $study] = $this->performed();

        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/files", ['file' => $this->upload('scan.jpg', '<?php echo "not an image";')])->assertStatus(422);
        $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
        $file = $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/files", ['file' => $this->upload('film.pdf', $pdf)])
            ->assertCreated()->assertJsonMissingPath('data.storage_path')->json('data');

        $stored = DB::table('imaging_files')->where('id', $file['id'])->value('storage_path');
        $this->assertStringStartsWith("imaging/{$this->org->id}/{$study}/", $stored);
        Storage::disk('local')->assertExists($stored);

        $this->as($this->radiologist)->get("/api/v1/imaging-files/{$file['id']}")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->as($this->doctor)->get("/api/v1/imaging-files/{$file['id']}")->assertNotFound();   // no final report yet
        $this->as($this->doctor)->postJson("/api/v1/imaging-studies/{$study}/files", ['file' => $this->upload('x.pdf', $pdf)])->assertForbidden();

        $report = $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'Clear lung fields.', 'impression' => 'Normal chest.'])->json('data.id');
        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/finalise")->assertOk();
        $this->as($this->doctor)->get("/api/v1/imaging-files/{$file['id']}")->assertOk();
        $this->assertTrue(AuditLog::query()->where('action', 'imaging_file.downloaded')->where('entity_id', $file['id'])->exists());
    }

    // ------------------------------------------------------------ reports

    public function test_reporting_needs_a_completed_study_and_one_report_per_study(): void
    {
        $req = $this->order($this->man)->json('data.id');
        $study = $this->as($this->radiologist)->postJson("/api/v1/imaging-requests/{$req}/start-study")->json('data.id');

        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'x', 'impression' => 'y'])->assertStatus(409)->assertJsonPath('error.code', 'study_not_complete');
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/complete")->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'x', 'impression' => 'y'])->assertForbidden();
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'Clear.', 'impression' => 'Normal.'])->assertCreated();
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'Again.', 'impression' => 'Again.'])->assertStatus(409)->assertJsonPath('error.code', 'report_exists');
    }

    public function test_report_lifecycle_draft_revise_finalise_amend_keeps_every_version(): void
    {
        [$req, $study] = $this->performed();
        $report = $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'Draft findings', 'impression' => 'Draft impression'])->assertCreated()->json('data.id');
        $this->assertStringNotContainsString('Draft findings', (string) DB::table('imaging_report_versions')->value('findings'), 'Report text is encrypted at rest.');

        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/versions", ['findings' => 'Better findings', 'impression' => 'Better impression', 'base_version_no' => 1])->assertOk();
        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/versions", ['findings' => 'Stale', 'impression' => 'Stale', 'base_version_no' => 1])
            ->assertStatus(409)->assertJsonPath('error.code', 'stale_version')->assertJsonPath('error.details.current_version_no', 2);
        $this->as($this->radiologistB)->postJson("/api/v1/imaging-reports/{$report}/versions", ['findings' => 'x', 'impression' => 'y', 'base_version_no' => 2])->assertStatus(403);
        $this->as($this->radiologistB)->postJson("/api/v1/imaging-reports/{$report}/finalise")->assertStatus(403);

        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/finalise")->assertOk()->assertJsonPath('data.final', true);
        $this->assertSame('reported', DB::table('imaging_requests')->where('id', $req)->value('status'));
        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/finalise")->assertStatus(409);
        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/versions", ['findings' => 'sneaky', 'impression' => 'sneaky', 'base_version_no' => 2])->assertStatus(409)->assertJsonPath('error.code', 'report_final');

        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/amend", ['findings' => 'Corrected', 'impression' => 'Corrected', 'reason' => 'x'])->assertStatus(422);
        $res = $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/amend", ['findings' => 'Corrected findings', 'impression' => 'Corrected impression',
            'reason' => 'Laterality was recorded incorrectly'])->assertOk();

        $versions = $res->json('data.versions');
        $this->assertSame(['Draft findings', 'Better findings', 'Corrected findings'], array_column($versions, 'findings'));
        $this->assertSame(['draft', 'draft', 'amendment'], array_column($versions, 'kind'));
        $this->assertSame([false, true, true], array_column($versions, 'signed'));
        $this->assertSame('Laterality was recorded incorrectly', AuditLog::query()->where('action', 'imaging_report.amended')->value('justification'));
    }

    public function test_clinicians_only_ever_see_the_final_version_of_a_report(): void
    {
        [$req, $study] = $this->performed();
        $report = $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'Preliminary: possible mass', 'impression' => 'Draft impression'])->json('data.id');

        $draftView = $this->as($this->doctor)->getJson("/api/v1/imaging-requests/{$req}")->assertOk();
        $this->assertStringNotContainsString('possible mass', $draftView->getContent(), 'A draft report must not reach the ordering clinician.');
        $draftView->assertJsonPath('data.report.status', 'pending');

        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/finalise")->assertOk();
        $this->as($this->doctor)->getJson("/api/v1/imaging-requests/{$req}")->assertJsonPath('data.report.findings', 'Preliminary: possible mass')->assertJsonPath('data.report.final', true);

        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/amend", ['findings' => 'Amended: cyst', 'impression' => 'Cyst', 'reason' => 'Re-review with prior imaging'])->assertOk();
        $this->as($this->doctor)->getJson("/api/v1/imaging-requests/{$req}")->assertJsonPath('data.report.findings', 'Amended: cyst');
    }

    public function test_report_history_is_immutable_at_the_database_level(): void
    {
        [$req, $study] = $this->performed();
        $report = $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'F', 'impression' => 'I'])->json('data.id');
        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/finalise")->assertOk();

        foreach ([
            fn () => DB::table('imaging_report_versions')->update(['findings' => 'tampered']),
            fn () => DB::table('imaging_report_versions')->delete(),
            fn () => DB::table('imaging_report_signatures')->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('Report history was rewritten.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------ scope and isolation

    public function test_imaging_is_scoped_to_facility_and_organization(): void
    {
        [$req, $study] = $this->performed();
        $f2 = $this->makeFacility($this->org, 'F2');
        $radF2 = $this->member($this->org, 'Radiologist', [$f2->id]);
        $b = $this->makeOrg('Org B', 'professional');
        $fb = $this->makeFacility($b, 'FB');
        $radB = $this->member($b, 'Radiologist', [$fb->id]);

        $this->as($radF2)->getJson("/api/v1/imaging-requests/{$req}")->assertNotFound();
        $this->as($radF2)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'x', 'impression' => 'y'])->assertNotFound();
        $this->assertSame([], $this->as($radF2)->getJson('/api/v1/imaging-requests')->json('data'));
        $this->actingAsMember($radB, $b)->getJson("/api/v1/imaging-requests/{$req}")->assertNotFound();
        $this->actingAsMember($radB, $b)->getJson('/api/v1/imaging-services')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_starter_plan_has_no_radiology_module(): void
    {
        $starter = $this->makeOrg('Starter Org', 'starter');
        $f = $this->makeFacility($starter, 'S1');
        $rad = $this->member($starter, 'Radiologist', [$f->id]);

        $this->actingAsMember($rad, $starter)->getJson('/api/v1/imaging-services')->assertForbidden()->assertJsonPath('error.code', 'module_not_enabled');
    }

    public function test_the_database_rejects_an_imaging_request_for_another_tenants_patient(): void
    {
        $b = $this->makeOrg('Org B');
        $patientB = $this->makePatient($b, $this->makeFacility($b, 'FB'));

        $this->expectException(QueryException::class);
        DB::table('imaging_requests')->insert(['id' => (string) Str::ulid(), 'organization_id' => $this->org->id, 'facility_id' => $this->f1->id, 'patient_id' => $patientB->id,
            'service_id' => $this->xray, 'service_name' => 'x', 'priority' => 'routine', 'status' => 'ordered', 'clinical_indication' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_hospital_administrators_manage_the_catalogue_but_cannot_report_or_read_images(): void
    {
        [$req, $study] = $this->performed();
        $admin = $this->member($this->org, 'Hospital Administrator');

        $this->as($admin)->postJson('/api/v1/imaging-services', ['code' => 'MRI1', 'name' => 'MRI brain', 'modality' => 'mri'])->assertCreated();
        $this->as($admin)->getJson("/api/v1/imaging-requests/{$req}")->assertForbidden();
        $this->as($admin)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'x', 'impression' => 'y'])->assertForbidden();
    }

    // ------------------------------------------------------------ review findings

    public function test_files_cannot_be_added_once_a_report_exists_and_uploads_are_audited(): void
    {
        [$req, $study] = $this->performed();
        $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";

        $file = $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/files", ['file' => $this->upload('a.pdf', $pdf)])->assertCreated()->json('data.id');
        $this->assertTrue(AuditLog::query()->where('action', 'imaging_file.uploaded')->where('entity_id', $file)->exists());

        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'F', 'impression' => 'I'])->assertCreated();
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/files", ['file' => $this->upload('b.pdf', $pdf)])
            ->assertStatus(409)->assertJsonPath('error.code', 'report_exists');
    }

    // ------------------------------------------------------------ what the screens read

    public function test_the_worklist_says_who_it_is_what_waits_and_how_much(): void
    {
        $asked = $this->order($this->man)->assertCreated()->json('data.id');
        $this->order($this->woman, $this->ultrasound, ['priority' => 'urgent'])->assertCreated();
        [$examined, $study] = $this->performed();
        [$drafted, $second] = $this->performed();
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$second}/report", ['findings' => 'Clear.', 'impression' => 'Normal.'])->assertCreated();
        $report = $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'Clear.', 'impression' => 'Normal.'])->json('data.id');
        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/finalise")->assertOk();

        $list = fn ($who, string $query) => $this->as($who)->getJson("/api/v1/imaging-requests?{$query}")->assertOk();
        $list($this->radiologistB, 'needs=open&counts=1')->assertJsonPath('counts', ['open' => 3, 'examine' => 2, 'finish' => 0, 'report' => 0, 'sign' => 1])
            ->assertJsonPath('data.0.service_name', 'Pelvic ultrasound')->assertJsonPath('data.0.patient.name', $this->woman->fullName())->assertJsonPath('data.0.needs', 'examine');
        $list($this->radiologistB, 'needs=sign')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $drafted)->assertJsonPath('data.0.reporter', $this->radiologist->name)->assertJsonPath('data.0.my_report', false);
        $list($this->radiologist, 'needs=sign')->assertJsonPath('data.0.my_report', true);
        $list($this->radiologist, 'needs=reported')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $examined)->assertJsonPath('data.0.needs', null);
        $list($this->doctor, 'mine=1')->assertJsonCount(4, 'data')->assertJsonPath('data.0.asked_by', $this->doctor->name);
        $list($this->member($this->org, 'Doctor', [$this->f1->id]), 'mine=1')->assertJsonCount(0, 'data');
        $this->assertContains($asked, array_column($list($this->doctor, "patient_id={$this->man->id}")->json('data'), 'id'));
        $this->as($this->doctor)->getJson('/api/v1/imaging-requests?needs=nonsense')->assertStatus(422);
    }

    public function test_the_worklist_loses_nobody_from_one_page_to_the_next(): void
    {
        $row = fn (int $n) => ['facility_id' => $this->f1->id, 'patient_id' => $this->man->id, 'service_id' => $this->xray, 'service_name' => 'Chest X-ray (PA)', 'ordered_by' => $this->doctor->id,
            'priority' => ['routine', 'urgent', 'stat'][$n % 3], 'status' => 'ordered', 'clinical_indication' => 'A reason'];
        app(TenantContext::class)->runAs($this->org->id, fn () => collect(range(1, 56))->each(fn ($n) => ImagingRequest::query()->create($row($n))));

        $first = $this->as($this->radiologist)->getJson('/api/v1/imaging-requests?needs=open')->assertOk()->assertJsonCount(50, 'data')->json();
        $rest = $this->as($this->radiologist)->getJson('/api/v1/imaging-requests?needs=open&cursor='.$first['next_cursor'])->assertOk()->json('data');
        $this->assertCount(56, array_unique([...array_column($first['data'], 'id'), ...array_column($rest, 'id')]));
        $this->assertSame('stat', $first['data'][0]['priority']);
    }

    public function test_a_request_says_what_each_person_may_do_next(): void
    {
        $id = $this->order($this->woman, null, ['pregnancy_checked' => true])->assertCreated()->json('data.id');
        $may = fn ($who) => array_keys(array_filter($this->as($who)->getJson("/api/v1/imaging-requests/{$id}")->assertOk()->json('data.allowed')));

        $this->as($this->radiologist)->getJson("/api/v1/imaging-requests/{$id}")->assertJsonPath('data.pregnancy_matters', true)->assertJsonPath('data.asked_by', $this->doctor->name)
            ->assertJsonPath('data.patient.date_of_birth', $this->woman->date_of_birth->toDateString())->assertJsonPath('data.modality', 'xray');
        $this->assertSame([['book', 'start', 'cancel'], ['cancel']], [$may($this->radiologist), $may($this->doctor)]);

        $study = $this->as($this->radiologist)->postJson("/api/v1/imaging-requests/{$id}/start-study")->json('data.id');
        $this->assertSame([['attach', 'finish'], []], [$may($this->radiologist), $may($this->doctor)]);
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/files", ['file' => $this->upload('film.pdf', "%PDF-1.4\n%%EOF\n")])->assertCreated();
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/complete")->assertOk();
        $this->assertSame(['attach', 'report'], $may($this->radiologist));
        $this->as($this->doctor)->getJson("/api/v1/imaging-requests/{$id}")->assertJsonPath('data.files', []);

        $report = $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'Clear.', 'impression' => 'Normal.'])->json('data.id');
        $this->assertSame([['change'], []], [$may($this->radiologist), $may($this->radiologistB)], 'A draft belongs to the person who writes it.');
        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/finalise")->assertOk();
        $this->assertSame([['amend'], []], [$may($this->radiologistB), $may($this->doctor)]);
        $this->as($this->radiologistB)->postJson("/api/v1/imaging-reports/{$report}/amend", ['findings' => 'Clear.', 'impression' => 'Normal chest.', 'reason' => 'The part of the body was missing.'])->assertOk();
        $this->as($this->doctor)->getJson("/api/v1/imaging-requests/{$id}")->assertJsonCount(1, 'data.files')->assertJsonPath('data.report.impression', 'Normal chest.')->assertJsonPath('data.report.signed_by_name', $this->radiologistB->name)
            ->assertJsonPath('data.report.amendment_reason', 'The part of the body was missing.')->assertJsonMissingPath('data.report.versions');
    }

    public function test_somebody_in_a_bed_gets_the_request_on_the_visit_of_the_stay(): void
    {
        $stay = app(TenantContext::class)->runAs($this->org->id, function () {
            $ward = Ward::query()->create(['facility_id' => $this->f1->id, 'name' => 'Ward 1', 'type' => 'general']);
            $bed = Bed::query()->create(['facility_id' => $this->f1->id, 'ward_id' => $ward->id, 'label' => 'B1']);

            return app(AdmissionService::class)->admit($this->f1->id, $this->woman->id, $bed->id, 'direct', 'Fever', null, null, null, $this->doctor);
        });
        $ask = fn (array $extra = []) => $this->as($this->doctor)->postJson("/api/v1/admissions/{$stay->id}/imaging-requests", ['service_id' => $this->xray, 'clinical_indication' => 'Cough and fever'] + $extra);

        $ask()->assertStatus(422)->assertJsonPath('error.code', 'pregnancy_check_required');
        $this->assertSame(0, DB::table('encounters')->count(), 'A question that was not answered leaves no empty visit behind.');
        $visit = $ask(['pregnancy_checked' => true, 'priority' => 'urgent'])->assertCreated()->assertJsonPath('data.priority', 'urgent')->json('data.encounter_id');
        $this->assertSame($visit, $ask(['pregnancy_checked' => true])->assertCreated()->json('data.encounter_id'));
        $this->as($this->radiologist)->postJson("/api/v1/admissions/{$stay->id}/imaging-requests", ['service_id' => $this->xray, 'clinical_indication' => 'Cough and fever'])->assertForbidden();
        $this->as($this->doctor)->postJson("/api/v1/admissions/{$stay->id}/discharge", ['type' => 'discharged', 'summary' => 'Better, goes home today.'])->assertOk();
        $ask(['pregnancy_checked' => true])->assertStatus(409)->assertJsonPath('error.code', 'not_admitted');
    }

    public function test_a_file_of_the_wrong_patient_can_be_taken_back_until_a_report_was_written_from_it(): void
    {
        [, $study] = $this->performed();
        $put = fn () => $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/files", ['file' => $this->upload('Ada Obi.pdf', "%PDF-1.4\n%%EOF\n")])->assertCreated()->json('data.id');
        $file = $put();
        $path = DB::table('imaging_files')->where('id', $file)->value('storage_path');
        $this->as($this->radiologist)->deleteJson("/api/v1/imaging-files/{$file}")->assertStatus(422);
        $this->as($this->doctor)->deleteJson("/api/v1/imaging-files/{$file}", ['reason' => 'Wrong patient'])->assertForbidden();
        $this->as($this->radiologist)->deleteJson("/api/v1/imaging-files/{$file}", ['reason' => 'Wrong patient'])->assertNoContent();
        Storage::disk('local')->assertMissing($path);
        $entry = AuditLog::query()->where('action', 'imaging_file.removed')->where('entity_id', $file)->firstOrFail();
        $this->assertStringNotContainsString('Ada Obi', json_encode($entry->toArray()));

        $kept = $put();
        $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'Clear.', 'impression' => 'Normal.'])->assertCreated();
        $this->as($this->radiologist)->deleteJson("/api/v1/imaging-files/{$kept}", ['reason' => 'Wrong patient'])->assertStatus(409)->assertJsonPath('error.code', 'report_exists');
        Storage::disk('local')->delete(DB::table('imaging_files')->where('id', $kept)->value('storage_path'));
        $this->as($this->radiologist)->getJson("/api/v1/imaging-files/{$kept}")->assertStatus(410);
    }

    public function test_the_department_hears_of_an_immediate_request_and_the_doctor_of_the_report(): void
    {
        $told = fn ($who) => DB::table('user_notifications')->where('user_id', $who->id)->orderBy('id')->pluck('title')->all();
        $this->order($this->man, null, ['priority' => 'urgent'])->assertCreated();
        $this->assertSame([], $told($this->radiologist));
        $this->order($this->man, null, ['priority' => 'stat'])->assertCreated();
        $this->assertSame(['An immediate imaging request'], $told($this->radiologist));

        [, $study] = $this->performed();
        $report = $this->as($this->radiologist)->postJson("/api/v1/imaging-studies/{$study}/report", ['findings' => 'Clear.', 'impression' => 'Normal.'])->json('data.id');
        $this->assertSame([], $told($this->doctor), 'A draft is nobody else\'s news.');
        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/finalise")->assertOk();
        $this->as($this->radiologist)->postJson("/api/v1/imaging-reports/{$report}/amend", ['findings' => 'A shadow on the left.', 'impression' => 'Needs a scan.', 'reason' => 'Seen on a second look.'])->assertOk();
        $this->assertSame(['An imaging report is ready', 'An imaging report was changed'], $told($this->doctor));
        $this->assertStringNotContainsString('shadow', json_encode(DB::table('user_notifications')->get()));
    }

    public function test_imaging_audit_entries_do_not_carry_clinical_free_text(): void
    {
        $this->order($this->woman, null, ['pregnancy_checked' => true, 'external_requester' => 'Dr Confidential Referrer Surulere'])->assertCreated();

        $audit = AuditLog::query()->get()->map(fn ($l) => $l->getRawOriginal('changes'))->implode(' ');
        $this->assertStringNotContainsString('Surulere', $audit);
        $this->assertStringNotContainsString('consolidation', $audit);
    }
}
