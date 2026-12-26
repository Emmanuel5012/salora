<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class LaboratoryTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $doctor;

    private $nurse;

    private $sciA;      // enters results

    private $sciB;      // verifies

    private $patient;   // female, 30

    private string $hbTest;

    private string $hbParam;

    private string $malariaTest;

    private string $malariaParam;

    protected function setUp(): void
    {
        parent::setUp();
        config(['salora.lab.qc_required' => false]);   // QC-requirement tests switch it back on
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Lab Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->sciA = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        $this->sciB = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1, ['sex' => 'female', 'date_of_birth' => now()->subYears(30)->format('Y-m-d')]);

        // Catalogue authored by the laboratory: the system ships no ranges of its own.
        $this->hbTest = $this->as($this->sciA)->postJson('/api/v1/lab-tests', [
            'code' => 'HB', 'name' => 'Haemoglobin', 'specimen_type' => 'blood', 'price_minor' => 150000, 'turnaround_hours' => 4,
        ])->assertCreated()->json('data.id');
        $this->hbParam = $this->as($this->sciA)->postJson("/api/v1/lab-tests/{$this->hbTest}/parameters", ['code' => 'HB', 'name' => 'Haemoglobin', 'unit' => 'g/dL'])->assertCreated()->json('data.id');
        $this->as($this->sciA)->postJson("/api/v1/lab-parameters/{$this->hbParam}/ranges", ['sex' => 'female', 'low' => 12, 'high' => 16, 'critical_low' => 7, 'critical_high' => 20])->assertCreated();
        $this->as($this->sciA)->postJson("/api/v1/lab-parameters/{$this->hbParam}/ranges", ['sex' => 'male', 'low' => 13, 'high' => 17, 'critical_low' => 7, 'critical_high' => 20])->assertCreated();

        $this->malariaTest = $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'MP', 'name' => 'Malaria parasite', 'specimen_type' => 'blood'])->json('data.id');
        $this->malariaParam = $this->as($this->sciA)->postJson("/api/v1/lab-tests/{$this->malariaTest}/parameters", [
            'code' => 'MP', 'name' => 'Malaria parasite', 'result_type' => 'option', 'options' => ['Not seen', 'Seen +', 'Seen ++'],
        ])->json('data.id');
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    /** Orders HB (and optionally MP) with an encounter and returns [requestId, itemIds keyed by test id]. */
    private function order(array $testIds = null, array $extra = []): array
    {
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->json('data.id');
        $res = $this->as($this->doctor)->postJson('/api/v1/lab-requests', ['patient_id' => $this->patient->id, 'encounter_id' => $enc, 'test_ids' => $testIds ?? [$this->hbTest]] + $extra)->assertCreated();

        return [$res->json('data.id'), collect($res->json('data.items'))->pluck('id', 'test_id')->all(), $enc];
    }

    /** Collect + receive so that results can be entered. */
    private function receive(string $requestId): void
    {
        $samples = $this->as($this->nurse)->postJson("/api/v1/lab-requests/{$requestId}/samples")->assertCreated()->json('data');
        foreach ($samples as $s) {
            $this->as($this->sciA)->postJson("/api/v1/lab-samples/{$s['id']}/receive")->assertOk();
        }
    }

    private function enterHb(string $item, string|float $value, $user = null)
    {
        return $this->as($user ?? $this->sciA)->postJson("/api/v1/lab-request-items/{$item}/results", ['results' => [['parameter_id' => $this->hbParam, 'value' => (string) $value]]]);
    }

    // ------------------------------------------------------------ catalogue

    public function test_the_catalogue_is_managed_by_the_lab_and_validated(): void
    {
        $this->as($this->doctor)->postJson('/api/v1/lab-tests', ['code' => 'X', 'name' => 'X', 'specimen_type' => 'blood'])->assertForbidden();
        $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'HB', 'name' => 'Dup', 'specimen_type' => 'blood'])->assertStatus(422);
        $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'ZZ', 'name' => 'Bad', 'specimen_type' => 'unicorn'])->assertStatus(422);
        $this->as($this->sciA)->postJson("/api/v1/lab-parameters/{$this->malariaParam}/ranges", ['low' => 1, 'high' => 2])->assertStatus(422);      // option parameter
        $this->as($this->sciA)->postJson("/api/v1/lab-parameters/{$this->hbParam}/ranges", ['low' => 10, 'high' => 5])->assertStatus(422);         // high < low
        $this->as($this->sciA)->postJson("/api/v1/lab-parameters/{$this->hbParam}/ranges", [])->assertStatus(422);

        $list = $this->as($this->doctor)->getJson('/api/v1/lab-tests?q=haemo')->assertOk()->json('data');
        $this->assertSame('HB', $list[0]['code']);
        $this->assertSame('g/dL', $list[0]['parameters'][0]['unit']);
        $this->as($this->member($this->org, 'Receptionist', [$this->f1->id]))->getJson('/api/v1/lab-tests')->assertForbidden();
    }

    // ------------------------------------------------------------ requests

    public function test_ordering_snapshots_the_test_and_checks_the_encounter(): void
    {
        [$id, $items, $enc] = $this->order([$this->hbTest, $this->malariaTest]);
        $this->assertCount(2, $items);
        $this->assertSame('Haemoglobin', DB::table('lab_request_items')->where('test_id', $this->hbTest)->value('test_name'));
        $this->assertSame(150000, (int) DB::table('lab_request_items')->where('test_id', $this->hbTest)->value('price_minor'));

        // Later catalogue edits do not rewrite what was ordered.
        $this->as($this->sciA)->patchJson("/api/v1/lab-tests/{$this->hbTest}", ['name' => 'Hb (renamed)'])->assertOk();
        $this->assertSame('Haemoglobin', DB::table('lab_request_items')->where('test_id', $this->hbTest)->value('test_name'));

        $this->as($this->doctor)->postJson('/api/v1/lab-requests', ['patient_id' => $this->patient->id, 'encounter_id' => $enc, 'test_ids' => ['nope']])->assertStatus(422)->assertJsonPath('error.code', 'unknown_test');
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'discharged'])->assertOk();
        $this->as($this->doctor)->postJson('/api/v1/lab-requests', ['patient_id' => $this->patient->id, 'encounter_id' => $enc, 'test_ids' => [$this->hbTest]])->assertStatus(409);
    }

    public function test_requests_without_an_encounter_need_an_external_requester_and_an_accessible_facility(): void
    {
        $base = ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id, 'test_ids' => [$this->hbTest]];
        $this->as($this->doctor)->postJson('/api/v1/lab-requests', $base)->assertStatus(422);
        $this->as($this->doctor)->postJson('/api/v1/lab-requests', $base + ['external_requester' => 'Dr. Bello, City Clinic'])->assertCreated();
        $f2 = $this->makeFacility($this->org, 'F2');
        $this->as($this->doctor)->postJson('/api/v1/lab-requests', ['facility_id' => $f2->id] + $base + ['external_requester' => 'Dr. Bello'])->assertNotFound();
        $this->as($this->member($this->org, 'Receptionist', [$this->f1->id]))->postJson('/api/v1/lab-requests', $base + ['external_requester' => 'x'])->assertForbidden();
    }

    // ------------------------------------------------------------ samples

    public function test_sample_collection_receipt_rejection_and_chain_of_custody(): void
    {
        [$id] = $this->order([$this->hbTest, $this->malariaTest]);   // both blood: one tube

        $samples = $this->as($this->nurse)->postJson("/api/v1/lab-requests/{$id}/samples")->assertCreated()->json('data');
        $this->assertCount(1, $samples);
        $this->assertMatchesRegularExpression('/^ACC-\d{8}-0001$/', $samples[0]['accession_number']);
        $this->as($this->nurse)->postJson("/api/v1/lab-requests/{$id}/samples")->assertStatus(409)->assertJsonPath('error.code', 'nothing_to_collect');
        $this->as($this->nurse)->postJson("/api/v1/lab-samples/{$samples[0]['id']}/receive")->assertForbidden();   // nurses collect, the lab receives

        $this->as($this->sciA)->postJson("/api/v1/lab-samples/{$samples[0]['id']}/reject", ['reason' => 'Haemolysed'])->assertOk();
        $again = $this->as($this->nurse)->postJson("/api/v1/lab-requests/{$id}/samples")->assertCreated()->json('data');
        $this->assertMatchesRegularExpression('/-0002$/', $again[0]['accession_number']);
        $this->as($this->sciA)->postJson("/api/v1/lab-samples/{$again[0]['id']}/receive")->assertOk();
        $this->as($this->sciA)->postJson("/api/v1/lab-samples/{$again[0]['id']}/receive")->assertStatus(422);

        $events = collect($this->as($this->sciA)->getJson("/api/v1/lab-samples/{$again[0]['id']}/events")->json('data'))->pluck('event')->all();
        $this->assertSame(['collected', 'received'], $events);
        try {
            DB::table('lab_sample_events')->delete();
            $this->fail('Chain of custody must be immutable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    // ------------------------------------------------------------ results

    public function test_results_need_a_received_sample_and_are_flagged_from_the_labs_own_ranges(): void
    {
        [$id, $items] = $this->order();
        $item = $items[$this->hbTest];

        $this->enterHb($item, 14)->assertStatus(409)->assertJsonPath('error.code', 'sample_not_received');
        $this->receive($id);

        $this->enterHb($item, 'abc')->assertStatus(422);
        $res = $this->enterHb($item, 11)->assertCreated();
        $this->assertSame('low', $res->json('data.0.flag'), 'Female range 12-16: 11 is low.');
        $this->assertSame('12 - 16 g/dL', $res->json('data.0.reference'));
        $this->enterHb($item, 14)->assertStatus(409)->assertJsonPath('error.code', 'results_already_entered');
        $this->assertSame('in_progress', DB::table('lab_requests')->where('id', $id)->value('status'));
        $this->assertSame('processing', DB::table('lab_samples')->where('request_id', $id)->value('status'));
        $raw = (string) DB::table('lab_results')->value('value');
        $this->assertNotSame('11', $raw, 'Result values are encrypted at rest.');
        $this->assertSame('11', \Illuminate\Support\Facades\Crypt::decryptString($raw));
    }

    public function test_sex_specific_ranges_and_missing_ranges(): void
    {
        $male = $this->makePatient($this->org, $this->f1, ['sex' => 'male', 'date_of_birth' => now()->subYears(40)->format('Y-m-d')]);
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $male->id, 'facility_id' => $this->f1->id])->json('data.id');
        $req = $this->as($this->doctor)->postJson('/api/v1/lab-requests', ['patient_id' => $male->id, 'encounter_id' => $enc, 'test_ids' => [$this->hbTest, $this->malariaTest]])->json('data');
        $this->receive($req['id']);
        $items = collect($req['items'])->pluck('id', 'test_id');

        // 12.5 is normal for a woman but LOW for a man (13-17).
        $this->assertSame('low', $this->enterHb($items[$this->hbTest], 12.5)->json('data.0.flag'));
        // An option parameter has no range: unflagged, which is not the same as normal.
        $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$items[$this->malariaTest]}/results", ['results' => [['parameter_id' => $this->malariaParam, 'value' => 'Maybe']]])->assertStatus(422);
        $ok = $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$items[$this->malariaTest]}/results", ['results' => [['parameter_id' => $this->malariaParam, 'value' => 'Not seen']]])->assertCreated();
        $this->assertSame('unflagged', $ok->json('data.0.flag'));
    }

    public function test_incomplete_or_foreign_parameters_are_rejected(): void
    {
        [$id, $items] = $this->order();
        $this->receive($id);
        $item = $items[$this->hbTest];

        $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/results", ['results' => []])->assertStatus(422);
        $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/results", ['results' => [['parameter_id' => $this->malariaParam, 'value' => 'Not seen']]])
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_parameter');
    }

    public function test_critical_values_raise_an_alert_that_must_be_acknowledged(): void
    {
        [$id, $items] = $this->order();
        $this->receive($id);
        $this->enterHb($items[$this->hbTest], 6.5)->assertCreated()->assertJsonPath('data.0.flag', 'critical_low');

        $alerts = $this->as($this->doctor)->getJson('/api/v1/critical-results')->assertOk()->json('data');
        $this->assertCount(1, $alerts);
        $this->assertSame('A critical result is awaiting laboratory verification.', $alerts[0]['summary'], 'Clinicians do not see the unverified value.');
        $this->assertStringContainsString('critical_low', $this->as($this->sciA)->getJson('/api/v1/critical-results')->json('data.0.summary'));
        $this->assertSame($this->doctor->id, $alerts[0]['ordered_by']);
        $this->assertSame(['id', 'mrn', 'name'], array_keys($alerts[0]['patient']), 'An alert says who it is about, and nothing more about them.');
        $this->assertSame($alerts[0]['patient_id'], $alerts[0]['patient']['id']);
        $this->assertSame($alerts[0]['patient'], $this->as($this->sciA)->getJson('/api/v1/lab-requests')->assertOk()->json('data.0.patient'), 'So does the laboratory work list.');

        $this->as($this->doctor)->postJson("/api/v1/critical-results/{$alerts[0]['id']}/acknowledge", [])->assertStatus(422);
        $this->as($this->doctor)->postJson("/api/v1/critical-results/{$alerts[0]['id']}/acknowledge", ['note' => 'Patient called back, transfusion arranged'])->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/critical-results/{$alerts[0]['id']}/acknowledge", ['note' => 'Again please'])->assertStatus(409);
        $this->assertSame([], $this->as($this->doctor)->getJson('/api/v1/critical-results')->json('data'));
        $this->assertTrue(AuditLog::query()->where('action', 'critical_result.acknowledged')->exists());
        $this->as($this->member($this->org, 'Receptionist', [$this->f1->id]))->getJson('/api/v1/critical-results')->assertForbidden();
    }

    // ------------------------------------------------------------ verification

    public function test_a_second_person_verifies_and_clinicians_only_see_verified_results(): void
    {
        [$id, $items] = $this->order();
        $item = $items[$this->hbTest];
        $this->receive($id);
        $this->enterHb($item, 13.5)->assertCreated();

        // Not verified yet: the ordering doctor sees the test but no result, and the report is empty.
        $seen = $this->as($this->doctor)->getJson("/api/v1/lab-requests/{$id}")->assertOk()->json('data.items.0');
        $this->assertSame('resulted', $seen['status']);
        $this->assertSame([], $seen['results']);
        $this->assertSame([], $this->as($this->doctor)->getJson("/api/v1/lab-requests/{$id}/report")->json('data.tests'));
        $this->assertCount(1, $this->as($this->sciA)->getJson("/api/v1/lab-requests/{$id}")->json('data.items.0.results'), 'Lab staff see unverified results.');

        $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved'])->assertForbidden()->assertJsonPath('error.code', 'second_person_required');
        $this->as($this->doctor)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved'])->assertForbidden();
        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved'])->assertOk()->assertJsonPath('data.status', 'verified');

        $this->assertSame('completed', DB::table('lab_requests')->where('id', $id)->value('status'));
        $report = $this->as($this->doctor)->getJson("/api/v1/lab-requests/{$id}/report")->assertOk();
        $report->assertJsonPath('data.complete', true)->assertJsonPath('data.tests.0.results.0.value', '13.5');
        $this->assertTrue(AuditLog::query()->where('action', 'lab_result.verified')->exists());
        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved'])->assertStatus(409);
    }

    public function test_the_second_person_rule_can_be_switched_off_by_policy(): void
    {
        config(['salora.lab.require_second_person' => false]);
        [$id, $items] = $this->order();
        $this->receive($id);
        $this->enterHb($items[$this->hbTest], 14)->assertCreated();

        $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$items[$this->hbTest]}/verify", ['outcome' => 'approved'])->assertOk();
    }

    public function test_a_rejected_verification_sends_the_test_back_and_reentry_supersedes(): void
    {
        [$id, $items] = $this->order();
        $item = $items[$this->hbTest];
        $this->receive($id);
        $this->enterHb($item, 99)->assertCreated();   // a typo

        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'rejected'])->assertStatus(422);   // comment required
        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'rejected', 'comment' => 'Implausible value, repeat'])->assertOk()->assertJsonPath('data.status', 'pending');

        $again = $this->enterHb($item, 9.9)->assertCreated();
        $current = $this->as($this->sciA)->getJson("/api/v1/lab-requests/{$id}")->json('data.items.0.results');
        $this->assertCount(1, $current, 'Only the re-entered value is current.');
        $this->assertSame('9.9', $current[0]['value']);
        $this->assertNotNull($again->json('data.0.supersedes_id'));
        $this->assertSame(2, DB::table('lab_results')->count(), 'The rejected value stays on record.');
    }

    public function test_corrections_supersede_and_require_reverification(): void
    {
        [$id, $items] = $this->order();
        $item = $items[$this->hbTest];
        $this->receive($id);
        $first = $this->enterHb($item, 13)->json('data.0.id');
        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved'])->assertOk();

        $this->as($this->sciA)->postJson("/api/v1/lab-results/{$first}/correct", ['value' => 6.1])->assertStatus(422);   // reason required
        $fix = $this->as($this->sciA)->postJson("/api/v1/lab-results/{$first}/correct", ['value' => 6.1, 'reason' => 'Transcription error from analyzer printout'])->assertCreated();
        $fix->assertJsonPath('data.supersedes_id', $first)->assertJsonPath('data.flag', 'critical_low');
        $this->as($this->sciA)->postJson("/api/v1/lab-results/{$first}/correct", ['value' => 5, 'reason' => 'Trying to fix the old one'])->assertStatus(409);

        $this->assertSame('resulted', DB::table('lab_request_items')->where('id', $item)->value('status'));
        $this->assertSame('in_progress', DB::table('lab_requests')->where('id', $id)->value('status'));
        $this->assertSame(1, DB::table('critical_result_alerts')->count(), 'The corrected value is critical and raises an alert.');
        $this->assertSame('Transcription error from analyzer printout', AuditLog::query()->where('action', 'lab_result.corrected')->value('justification'));
        $this->assertSame([], $this->as($this->doctor)->getJson("/api/v1/lab-requests/{$id}")->json('data.items.0.results'), 'A corrected result is hidden from clinicians until re-verified.');

        try {
            DB::table('lab_results')->where('id', $first)->update(['flag' => 'normal']);
            $this->fail('Lab results must be immutable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    // ------------------------------------------------------------ quality control

    public function test_a_failed_quality_control_run_blocks_result_entry_until_a_passing_run(): void
    {
        [$id, $items] = $this->order();
        $this->receive($id);
        $qc = ['facility_id' => $this->f1->id, 'parameter_id' => $this->hbParam, 'level' => 'normal', 'acceptable_low' => 12.8, 'acceptable_high' => 13.2];

        $this->as($this->sciA)->postJson('/api/v1/lab-quality-controls', ['measured_value' => 14.1] + $qc)->assertCreated()->assertJsonPath('data.outcome', 'fail');
        $this->enterHb($items[$this->hbTest], 13)->assertStatus(409)->assertJsonPath('error.code', 'qc_failed');

        $this->as($this->sciA)->postJson('/api/v1/lab-quality-controls', ['measured_value' => 13.0] + $qc)->assertCreated()->assertJsonPath('data.outcome', 'pass');
        $this->enterHb($items[$this->hbTest], 13)->assertCreated();
        $this->as($this->doctor)->postJson('/api/v1/lab-quality-controls', ['measured_value' => 13.0] + $qc)->assertForbidden();
        $this->assertCount(2, $this->as($this->sciA)->getJson('/api/v1/lab-quality-controls')->json('data'));
    }

    // ------------------------------------------------------------ cancel, scope, isolation

    public function test_requests_with_results_cannot_be_cancelled(): void
    {
        [$id1] = $this->order();
        $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$id1}/cancel", ['reason' => 'Ordered in error'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('cancelled', DB::table('lab_request_items')->where('request_id', $id1)->value('status'));

        [$id2, $items] = $this->order();
        $this->receive($id2);
        $this->enterHb($items[$this->hbTest], 13)->assertCreated();
        $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$id2}/cancel", ['reason' => 'Changed my mind'])->assertStatus(409);
    }

    public function test_lab_requests_are_scoped_to_facility_and_organization(): void
    {
        [$id, $items] = $this->order();
        $this->receive($id);
        $f2 = $this->makeFacility($this->org, 'F2');
        $sciF2 = $this->member($this->org, 'Laboratory Scientist', [$f2->id]);
        $b = $this->makeOrg('Org B', 'professional');
        $fb = $this->makeFacility($b, 'FB');
        $sciB2 = $this->member($b, 'Laboratory Scientist', [$fb->id]);

        $this->as($sciF2)->getJson("/api/v1/lab-requests/{$id}")->assertNotFound();
        $this->as($sciF2)->postJson("/api/v1/lab-request-items/{$items[$this->hbTest]}/results", ['results' => [['parameter_id' => $this->hbParam, 'value' => '13']]])->assertNotFound();
        $this->assertSame([], $this->as($sciF2)->getJson('/api/v1/lab-requests')->json('data'));
        $this->actingAsMember($sciB2, $b)->getJson("/api/v1/lab-requests/{$id}")->assertNotFound();
        $this->actingAsMember($sciB2, $b)->getJson('/api/v1/lab-tests')->assertOk()->assertJsonCount(0, 'data');   // catalogues are per organization
    }

    public function test_the_database_rejects_a_lab_request_for_another_tenants_patient(): void
    {
        $b = $this->makeOrg('Org B');
        $patientB = $this->makePatient($b, $this->makeFacility($b, 'FB'));

        $this->expectException(QueryException::class);
        DB::table('lab_requests')->insert(['id' => (string) Str::ulid(), 'organization_id' => $this->org->id, 'facility_id' => $this->f1->id, 'patient_id' => $patientB->id,
            'priority' => 'routine', 'status' => 'ordered', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_urgent_requests_sort_first_for_the_bench(): void
    {
        [$routine] = $this->order();
        [$stat] = $this->order(null, ['priority' => 'stat', 'duplicate_override_reason' => 'Test setup: same test ordered at a different priority.']);
        [$urgent] = $this->order(null, ['priority' => 'urgent', 'duplicate_override_reason' => 'Test setup: same test ordered at a different priority.']);

        $order = collect($this->as($this->sciA)->getJson('/api/v1/lab-requests')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$stat, $urgent, $routine], $order);
    }

    // ------------------------------------------------------------ review findings

    public function test_every_open_request_is_reached_by_paging_and_none_twice(): void
    {
        $base = ['organization_id' => $this->org->id, 'facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'status' => 'ordered', 'external_requester' => 'Clinic'];
        // Older routine requests, newer urgent ones, and a tie on the time: page one ends inside the urgent group.
        foreach (range(1, 20) as $i) {
            DB::table('lab_requests')->insert($base + ['id' => (string) \Illuminate\Support\Str::ulid(), 'priority' => 'routine', 'request_number' => "R{$i}", 'created_at' => now()->subDays(3), 'updated_at' => now()]);
        }
        foreach (range(1, 60) as $i) {
            DB::table('lab_requests')->insert($base + ['id' => (string) \Illuminate\Support\Str::ulid(), 'priority' => 'urgent', 'request_number' => "U{$i}", 'created_at' => now()->subDay(), 'updated_at' => now()]);
        }
        $first = $this->as($this->sciA)->getJson('/api/v1/lab-requests')->assertOk();
        $second = $this->as($this->sciA)->getJson('/api/v1/lab-requests?cursor='.$first->json('next_cursor'))->assertOk();
        $seen = [...$first->json('data.*.id'), ...$second->json('data.*.id')];
        $this->assertNull($second->json('next_cursor'));
        $this->assertCount(80, $seen);
        $this->assertCount(80, array_unique($seen));
        $this->assertSame(array_merge(array_fill(0, 60, 'urgent'), array_fill(0, 20, 'routine')), [...$first->json('data.*.priority'), ...$second->json('data.*.priority')]);
    }

    public function test_the_worklist_says_what_each_request_is_waiting_for(): void
    {
        $urine = $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'UR', 'name' => 'Urinalysis', 'specimen_type' => 'urine'])->json('data.id');
        [$id, $items] = $this->order([$this->hbTest, $urine]);
        $needs = fn () => $this->as($this->sciA)->getJson('/api/v1/lab-requests?needs=open')->assertOk()->json('data.0.needs');
        $counts = fn () => $this->as($this->sciA)->getJson('/api/v1/lab-requests?counts=1')->assertOk()->json('counts');
        $this->assertSame(['collect'], $needs());
        $this->assertSame(['open' => 1, 'collect' => 1, 'receive' => 0, 'enter' => 0, 'verify' => 0, 'overdue' => 0], $counts());
        $row = $this->as($this->nurse)->getJson('/api/v1/lab-requests?needs=collect')->assertOk()->json('data.0');
        $this->assertSame(['Haemoglobin', 'Urinalysis'], collect($row['tests'])->sort()->values()->all());
        $this->assertFalse($row['overdue']);

        $samples = collect($this->as($this->nurse)->postJson("/api/v1/lab-requests/{$id}/samples")->assertCreated()->json('data'))->keyBy('specimen_type');
        $this->assertSame(['receive'], $needs());
        $this->as($this->sciA)->postJson("/api/v1/lab-samples/{$samples['blood']['id']}/receive")->assertOk();
        $this->assertSame(['receive', 'enter'], $needs());
        // A rejected tube has to be taken again, while the other one can already be worked on.
        $this->as($this->sciA)->postJson("/api/v1/lab-samples/{$samples['urine']['id']}/reject", ['reason' => 'Leaking container'])->assertOk();
        $this->assertSame(['collect', 'enter'], $needs());
        $this->enterHb($items[$this->hbTest], 13)->assertCreated();
        $this->assertSame(['collect', 'verify'], $needs());
        $this->as($this->sciA)->getJson('/api/v1/lab-requests?needs=enter')->assertOk()->assertJsonCount(0, 'data');

        // The number on a tube finds its request; a wildcard finds nothing.
        $this->as($this->sciA)->getJson('/api/v1/lab-requests?q='.$samples['blood']['accession_number'])->assertOk()->assertJsonPath('data.0.id', $id);
        $this->as($this->sciA)->getJson('/api/v1/lab-requests?q=%25')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->sciA)->getJson('/api/v1/lab-requests?needs=lunch')->assertStatus(422);

        $this->travel(5)->hours();   // haemoglobin was promised in four
        $this->assertSame(1, $counts()['overdue']);
        $this->as($this->sciA)->getJson('/api/v1/lab-requests?needs=open')->assertJsonPath('data.0.overdue', true);

        // Somebody at another facility counts only their own.
        $f2 = $this->makeFacility($this->org, 'F2');
        $other = $this->member($this->org, 'Laboratory Scientist', [$f2->id]);
        $this->assertSame(0, $this->as($other)->getJson('/api/v1/lab-requests?counts=1')->assertOk()->json('counts.open'));
    }

    public function test_a_request_names_its_patient_and_tells_the_bench_what_to_fill_in(): void
    {
        config(['salora.lab.qc_required' => true]);
        [$id, $items] = $this->order([$this->hbTest]);
        $show = fn ($who) => $this->as($who)->getJson("/api/v1/lab-requests/{$id}")->assertOk()->json('data');
        $this->receive($id);

        $seen = $show($this->sciA);
        $this->assertSame([$this->patient->mrn, $this->patient->fullName(), 'female'], [$seen['patient']['mrn'], $seen['patient']['name'], $seen['patient']['sex']]);
        $this->assertSame($this->doctor->name, $seen['ordered_by_name']);
        $this->assertSame(['enter'], $seen['needs']);
        $this->assertSame(['Haemoglobin', 'g/dL', 'numeric'], [$seen['items'][0]['parameters'][0]['name'], $seen['items'][0]['parameters'][0]['unit'], $seen['items'][0]['parameters'][0]['result_type']]);
        $this->assertStringContainsString('No passing quality-control run', $seen['items'][0]['parameters'][0]['qc_problem']);

        $this->as($this->sciA)->postJson('/api/v1/lab-quality-controls', ['facility_id' => $this->f1->id, 'parameter_id' => $this->hbParam, 'level' => 'normal', 'measured_value' => 13, 'acceptable_low' => 12, 'acceptable_high' => 14])->assertCreated();
        $this->assertNull($show($this->sciA)['items'][0]['parameters'][0]['qc_problem']);
        $this->as($this->sciA)->getJson('/api/v1/lab-quality-controls')->assertOk()->assertJsonPath('data.0.parameter', 'Haemoglobin')->assertJsonPath('data.0.result_type', 'numeric')->assertJsonPath('data.0.performed_by_name', $this->sciA->name);

        // The person who entered the values is told before trying that someone else must check them.
        $this->enterHb($items[$this->hbTest], 13)->assertCreated();
        $this->assertTrue($show($this->sciA)['items'][0]['second_person_needed']);
        $this->assertFalse($show($this->sciB)['items'][0]['second_person_needed']);
        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$items[$this->hbTest]}/verify", ['outcome' => 'rejected', 'comment' => 'Clotted sample'])->assertOk();
        $this->assertSame('Clotted sample', $show($this->sciA)['items'][0]['sent_back_because']);

        // The ward sees which tube to use, and none of the unchecked work.
        $ward = $show($this->nurse)['items'][0];
        $this->assertSame('blood', $ward['specimen_type']);
        $this->assertSame([], $ward['results']);
        foreach (['parameters', 'sent_back_because', 'second_person_needed'] as $private) {
            $this->assertArrayNotHasKey($private, $ward);
        }
    }

    public function test_a_recent_passing_qc_run_is_required_before_results_can_be_entered(): void
    {
        config(['salora.lab.qc_required' => true]);
        [$id, $items] = $this->order();
        $this->receive($id);
        $qc = ['facility_id' => $this->f1->id, 'parameter_id' => $this->hbParam, 'level' => 'normal', 'acceptable_low' => 12.8, 'acceptable_high' => 13.2, 'measured_value' => 13.0];

        $this->enterHb($items[$this->hbTest], 13)->assertStatus(409)->assertJsonPath('error.code', 'qc_required');   // no QC at all

        $this->as($this->sciA)->postJson('/api/v1/lab-quality-controls', $qc)->assertCreated();
        $this->travel(25)->hours();
        $this->enterHb($items[$this->hbTest], 13)->assertStatus(409)->assertJsonPath('error.code', 'qc_required');   // stale pass

        $this->as($this->sciA)->postJson('/api/v1/lab-quality-controls', $qc)->assertCreated();
        $this->enterHb($items[$this->hbTest], 13)->assertCreated();
    }

    public function test_clinicians_are_told_a_critical_result_exists_but_not_its_value_until_it_is_verified(): void
    {
        [$id, $items] = $this->order();
        $this->receive($id);
        $this->enterHb($items[$this->hbTest], 6.5)->assertCreated();

        $pending = $this->as($this->nurse)->getJson('/api/v1/critical-results')->assertOk();
        $this->assertStringNotContainsString('critical_low', $pending->getContent());
        $this->assertStringNotContainsString('Haemoglobin', $pending->getContent());
        $pending->assertJsonPath('data.0.pending_verification', true)->assertJsonPath('data.0.result_id', null);
        $this->assertStringContainsString('6.5', $this->as($this->sciA)->getJson('/api/v1/critical-results')->getContent(), 'Lab staff see the value.');

        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$items[$this->hbTest]}/verify", ['outcome' => 'approved'])->assertOk();
        $this->assertStringContainsString('6.5', $this->as($this->nurse)->getJson('/api/v1/critical-results')->getContent());
    }

    public function test_the_database_allows_a_result_to_be_superseded_only_once(): void
    {
        [$id, $items] = $this->order();
        $this->receive($id);
        $first = $this->enterHb($items[$this->hbTest], 13)->json('data.0.id');
        $this->as($this->sciA)->postJson("/api/v1/lab-results/{$first}/correct", ['value' => 12, 'reason' => 'First correction made here'])->assertCreated();

        $row = (array) DB::table('lab_results')->where('supersedes_id', $first)->first();
        $row['id'] = (string) Str::ulid();

        $this->expectException(QueryException::class);   // a racing second correction would hit this unique index
        DB::table('lab_results')->insert($row);
    }

    public function test_free_text_clinical_details_do_not_reach_the_audit_log(): void
    {
        [$id] = $this->order(null, ['clinical_notes' => 'Suspected leukaemia family history']);
        $sample = $this->as($this->nurse)->postJson("/api/v1/lab-requests/{$id}/samples")->json('data.0.id');
        $this->as($this->sciA)->postJson("/api/v1/lab-samples/{$sample}/reject", ['reason' => 'Haemolysed specimen from Mr Adewale'])->assertOk();
        $this->as($this->doctor)->postJson('/api/v1/lab-requests', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id, 'test_ids' => [$this->hbTest], 'duplicate_override_reason' => 'Test setup: external request for the same test.',
            'external_requester' => 'Dr Private Clinic Ikeja'])->assertCreated();

        $audit = AuditLog::query()->get()->map(fn ($l) => $l->getRawOriginal('changes'))->implode(' ');
        foreach (['leukaemia', 'Adewale', 'Ikeja'] as $needle) {
            $this->assertStringNotContainsString($needle, $audit);
        }
    }
}
