<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Delta checks, auto-verification, culture and sensitivity, send-outs and analyser staging. */
class LabExtrasTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $doctor;

    private $nurse;

    private $sciA;

    private $sciB;

    private $sciF2;

    private $patient;

    private string $hb;

    private string $hbParam;

    protected function setUp(): void
    {
        parent::setUp();
        config(['salora.lab.qc_required' => false]);
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Lab Extras Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->sciA = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        $this->sciB = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        $this->sciF2 = $this->member($this->org, 'Laboratory Scientist', [$this->f2->id]);
        $this->patient = $this->makePatient($this->org, $this->f1, ['sex' => 'female', 'date_of_birth' => now()->subYears(30)->format('Y-m-d')]);

        $this->hb = $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'HB', 'name' => 'Haemoglobin', 'specimen_type' => 'blood'])->json('data.id');
        $this->hbParam = $this->as($this->sciA)->postJson("/api/v1/lab-tests/{$this->hb}/parameters", ['code' => 'HB', 'name' => 'Haemoglobin', 'unit' => 'g/dL'])->json('data.id');
        $this->as($this->sciA)->postJson("/api/v1/lab-parameters/{$this->hbParam}/ranges", ['low' => 12, 'high' => 16, 'critical_low' => 6, 'critical_high' => 22])->assertCreated();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function order(string $test, array $extra = [])
    {
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->json('data.id');

        return $this->as($this->doctor)->postJson('/api/v1/lab-requests', $extra + ['patient_id' => $this->patient->id, 'encounter_id' => $enc, 'test_ids' => [$test],
            'duplicate_override_reason' => 'Test setup: the same test is ordered again for the same patient.'])->assertCreated();
    }

    /** @return array{0: string, 1: string, 2: array} request id, item id, the samples */
    private function received(string $test, array $extra = []): array
    {
        $res = $this->order($test, $extra);
        $samples = $this->as($this->nurse)->postJson('/api/v1/lab-requests/'.$res->json('data.id').'/samples')->assertCreated()->json('data');
        foreach ($samples as $s) {
            $this->as($this->sciA)->postJson("/api/v1/lab-samples/{$s['id']}/receive")->assertOk();
        }

        return [$res->json('data.id'), $res->json('data.items.0.id'), $samples];
    }

    private function enter(string $item, string $value)
    {
        return $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/results", ['results' => [['parameter_id' => $this->hbParam, 'value' => $value]]]);
    }

    private function verify(string $item, array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->sciB)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved'] + $extra);
    }

    // ------------------------------------------------------------ delta checks

    public function test_a_large_change_from_the_last_verified_value_is_flagged_and_needs_review(): void
    {
        $this->as($this->sciA)->patchJson("/api/v1/lab-parameters/{$this->hbParam}", ['delta_percent' => 20])->assertOk();
        [, $first] = $this->received($this->hb);
        $this->enter($first, '13.0')->assertCreated()->assertJsonPath('data.0.delta_flag', false);
        $this->verify($first)->assertOk();

        [, $second] = $this->received($this->hb);
        $row = $this->enter($second, '9.0')->assertCreated()->json('data.0');
        $this->assertTrue($row['delta_flag']);
        $this->assertEquals(13.0, $row['delta_previous']);
        $this->assertEquals(-30.8, $row['delta_change_percent']);

        $err = $this->verify($second)->assertStatus(409)->assertJsonPath('error.code', 'delta_review_required');
        $this->assertEquals(-30.8, $err->json('error.details.flagged.0.change_percent'));
        $this->verify($second, ['delta_reviewed' => true])->assertOk();
        $this->assertSame(1, DB::table('lab_result_verifications')->where('request_item_id', $second)->where('delta_reviewed', true)->count());
    }

    public function test_a_small_change_an_unconfigured_parameter_and_an_old_value_are_not_flagged(): void
    {
        [, $first] = $this->received($this->hb);
        $this->enter($first, '13.0')->assertCreated();
        $this->verify($first)->assertOk();

        // no delta limit set: never flagged however big the change
        [, $noLimit] = $this->received($this->hb);
        $this->enter($noLimit, '8.0')->assertCreated()->assertJsonPath('data.0.delta_flag', false);
        $this->verify($noLimit)->assertOk();

        $this->as($this->sciA)->patchJson("/api/v1/lab-parameters/{$this->hbParam}", ['delta_percent' => 20])->assertOk();
        [, $small] = $this->received($this->hb);
        $this->enter($small, '9.0')->assertCreated()->assertJsonPath('data.0.delta_flag', false);   // 8.0 to 9.0 is +12.5 percent
        $this->verify($small)->assertOk();

        Carbon::setTestNow(now()->addDays(40));   // the previous verified value is older than the 30 day window
        [, $late] = $this->received($this->hb);
        $this->enter($late, '15.5')->assertCreated()->assertJsonPath('data.0.delta_flag', false)->assertJsonPath('data.0.delta_previous', null);
    }

    public function test_an_unverified_value_is_never_the_comparison(): void
    {
        $this->as($this->sciA)->patchJson("/api/v1/lab-parameters/{$this->hbParam}", ['delta_percent' => 20])->assertOk();
        [, $first] = $this->received($this->hb);
        $this->enter($first, '13.0')->assertCreated();   // entered but never verified
        [, $second] = $this->received($this->hb);
        $this->enter($second, '8.0')->assertCreated()->assertJsonPath('data.0.delta_flag', false);
        $this->as($this->sciA)->patchJson("/api/v1/lab-parameters/{$this->hbParam}", ['delta_percent' => 0])->assertStatus(422);
    }

    // ------------------------------------------------------------ auto-verification

    public function test_auto_verification_is_off_unless_the_organization_and_the_test_both_opt_in(): void
    {
        $this->as($this->sciA)->patchJson("/api/v1/lab-tests/{$this->hb}", ['auto_verify' => true])->assertOk();
        [, $item] = $this->received($this->hb);
        $this->enter($item, '13.5')->assertCreated();
        $this->assertSame('resulted', DB::table('lab_request_items')->where('id', $item)->value('status'), 'The organization switch is off, so a second person is still needed.');

        config(['salora.lab.auto_verification' => true]);
        $this->as($this->sciA)->patchJson("/api/v1/lab-tests/{$this->hb}", ['auto_verify' => false])->assertOk();
        [, $notMarked] = $this->received($this->hb);
        $this->enter($notMarked, '13.5')->assertCreated();
        $this->assertSame('resulted', DB::table('lab_request_items')->where('id', $notMarked)->value('status'), 'The test is not marked for it.');
    }

    public function test_a_normal_value_is_verified_automatically_and_anything_else_waits_for_a_person(): void
    {
        config(['salora.lab.auto_verification' => true]);
        $this->as($this->sciA)->patchJson("/api/v1/lab-tests/{$this->hb}", ['auto_verify' => true])->assertOk();

        [$req, $item] = $this->received($this->hb);
        $this->enter($item, '13.5')->assertCreated();
        $this->assertSame('verified', DB::table('lab_request_items')->where('id', $item)->value('status'));
        $v = DB::table('lab_result_verifications')->where('request_item_id', $item)->first();
        $this->assertSame(1, (int) $v->auto);
        $this->assertSame('completed', DB::table('lab_requests')->where('id', $req)->value('status'));
        $this->assertTrue(AuditLog::query()->where('action', 'lab_result.auto_verified')->where('entity_id', $item)->exists());
        $report = $this->as($this->doctor)->getJson("/api/v1/lab-requests/{$req}/report")->json('data');
        $this->assertSame('Automatic verification', $report['tests'][0]['verified_by']);
        $this->assertTrue($report['tests'][0]['auto_verified']);

        [, $high] = $this->received($this->hb);
        $this->enter($high, '17.5')->assertCreated();   // above the range: flagged high
        $this->assertSame('resulted', DB::table('lab_request_items')->where('id', $high)->value('status'));
        $this->verify($high)->assertOk();

        $this->as($this->sciA)->patchJson("/api/v1/lab-parameters/{$this->hbParam}", ['delta_percent' => 10])->assertOk();
        [, $jump] = $this->received($this->hb);
        $this->enter($jump, '12.5')->assertCreated();   // normal, but 28.6 percent below the last verified 17.5
        $this->assertSame('resulted', DB::table('lab_request_items')->where('id', $jump)->value('status'), 'A delta flag stops auto-verification.');
    }

    public function test_a_value_with_no_configured_range_is_not_auto_verified(): void
    {
        config(['salora.lab.auto_verification' => true]);
        $glu = $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'GLU', 'name' => 'Glucose', 'specimen_type' => 'serum'])->json('data.id');
        $param = $this->as($this->sciA)->postJson("/api/v1/lab-tests/{$glu}/parameters", ['code' => 'GLU', 'name' => 'Glucose', 'unit' => 'mmol/L'])->json('data.id');
        $this->as($this->sciA)->patchJson("/api/v1/lab-tests/{$glu}", ['auto_verify' => true])->assertOk();
        [, $item] = $this->received($glu);
        $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/results", ['results' => [['parameter_id' => $param, 'value' => '5.0']]])->assertCreated()->assertJsonPath('data.0.flag', 'unflagged');
        $this->assertSame('resulted', DB::table('lab_request_items')->where('id', $item)->value('status'), 'Unflagged is not normal.');
    }

    // ------------------------------------------------------------ microbiology

    private function microTest(string $specimen = 'swab'): string
    {
        return $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'CS'.$specimen, 'name' => 'Culture and sensitivity '.$specimen, 'specimen_type' => $specimen, 'kind' => 'microbiology'])->assertCreated()->json('data.id');
    }

    private function micro(string $item, array $extra = [], $user = null)
    {
        return $this->as($user ?? $this->sciA)->postJson("/api/v1/lab-request-items/{$item}/microbiology", $extra + ['growth' => 'growth', 'gram_stain' => 'Gram-negative bacilli',
            'organisms' => [['name' => 'Escherichia coli', 'colony_count' => '>10^5 cfu/mL', 'susceptibilities' => [
                ['antibiotic' => 'Ciprofloxacin', 'interpretation' => 'S', 'mic' => '0.25'], ['antibiotic' => 'Amoxicillin', 'interpretation' => 'R', 'zone_mm' => 6]]]]]);
    }

    public function test_a_culture_report_is_entered_verified_and_seen_by_the_clinician_only_once_verified(): void
    {
        $cs = $this->microTest();
        [$req, $item] = $this->received($cs);
        $this->enter($item, '1')->assertStatus(409)->assertJsonPath('error.code', 'use_microbiology_entry');
        $this->micro($item, ['growth' => 'growth', 'organisms' => []])->assertStatus(422)->assertJsonPath('error.code', 'organism_required');
        $this->micro($item, ['growth' => 'no_growth'])->assertStatus(422)->assertJsonPath('error.code', 'no_organisms_expected');
        $this->micro($item, ['organisms' => [['name' => 'E. coli', 'susceptibilities' => [['antibiotic' => 'Cipro', 'interpretation' => 'S'], ['antibiotic' => 'cipro', 'interpretation' => 'R']]]]])->assertStatus(422)->assertJsonPath('error.code', 'duplicate_antibiotic');
        $this->micro($item, ['organisms' => [['name' => 'E. coli', 'susceptibilities' => [['antibiotic' => 'Cipro', 'interpretation' => 'X']]]]])->assertStatus(422);
        $this->micro($item, [], $this->doctor)->assertForbidden();

        $r = $this->micro($item)->assertCreated()->json('data');
        $this->assertSame(1, $r['version']);
        $this->assertSame('Escherichia coli', $r['isolates'][0]['organism']);
        $this->assertSame(['S', 'R'], array_column($r['isolates'][0]['susceptibilities'], 'interpretation'));
        $this->assertStringNotContainsString('Gram-negative', (string) DB::table('micro_reports')->value('gram_stain'), 'Encrypted at rest.');
        $this->assertSame('resulted', DB::table('lab_request_items')->where('id', $item)->value('status'));

        $this->as($this->doctor)->getJson("/api/v1/lab-request-items/{$item}/microbiology")->assertNotFound();   // not verified yet
        $this->assertSame([], $this->as($this->doctor)->getJson("/api/v1/lab-requests/{$req}/report")->json('data.tests'));
        $this->verify($item, [], $this->sciA)->assertStatus(403)->assertJsonPath('error.code', 'second_person_required');
        $this->verify($item)->assertOk();

        $seen = $this->as($this->doctor)->getJson("/api/v1/lab-request-items/{$item}/microbiology")->assertOk()->json('data');
        $this->assertSame('growth', $seen['growth']);
        $report = $this->as($this->doctor)->getJson("/api/v1/lab-requests/{$req}/report")->json('data.tests.0.microbiology');
        $this->assertSame('Ciprofloxacin', $report['isolates'][0]['susceptibilities'][0]['antibiotic']);
        $this->assertSame('completed', DB::table('lab_requests')->where('id', $req)->value('status'));
    }

    public function test_a_culture_needs_a_received_sample_and_a_correction_keeps_the_old_version(): void
    {
        $cs = $this->microTest();
        $res = $this->order($cs);
        $item = $res->json('data.items.0.id');
        $this->micro($item)->assertStatus(409)->assertJsonPath('error.code', 'sample_not_received');
        $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$this->hb}/microbiology", ['growth' => 'no_growth'])->assertNotFound();

        foreach ($this->as($this->nurse)->postJson('/api/v1/lab-requests/'.$res->json('data.id').'/samples')->json('data') as $s) {
            $this->as($this->sciA)->postJson("/api/v1/lab-samples/{$s['id']}/receive")->assertOk();
        }
        $this->micro($item)->assertCreated();
        $this->verify($item)->assertOk();

        $this->micro($item, ['growth' => 'contaminated', 'organisms' => []])->assertStatus(422)->assertJsonPath('error.code', 'correction_reason_required');
        $v2 = $this->micro($item, ['growth' => 'contaminated', 'organisms' => [], 'correction_reason' => 'Mixed flora on re-read, sample contaminated'])->assertCreated()->json('data');
        $this->assertSame(2, $v2['version']);
        $this->assertSame('resulted', DB::table('lab_request_items')->where('id', $item)->value('status'), 'A corrected report needs verifying again.');
        $this->assertSame(2, DB::table('micro_reports')->where('request_item_id', $item)->count(), 'The first version is kept.');
        $history = $this->as($this->sciA)->getJson("/api/v1/lab-request-items/{$item}/microbiology")->json('data.history');
        $this->assertSame([1, 2], array_column($history, 'version'));

        $this->expectException(QueryException::class);
        DB::table('micro_reports')->update(['growth' => 'no_growth']);
    }

    public function test_growth_from_a_sterile_site_notifies_the_ordering_clinician(): void
    {
        $cs = $this->microTest('blood');
        [, $item] = $this->received($cs);
        $this->micro($item)->assertCreated();
        $n = $this->as($this->doctor)->getJson('/api/v1/notifications?unread=1')->json('data');
        $this->assertSame('critical_result', $n[0]['kind']);
        $this->assertStringNotContainsString('coli', json_encode($n));

        [, $swab] = $this->received($this->microTest('swab'));
        $this->micro($swab)->assertCreated();
        $this->assertCount(1, $this->as($this->doctor)->getJson('/api/v1/notifications?unread=1')->json('data'), 'A wound swab is not a sterile site.');
    }

    // ------------------------------------------------------------ outsourced tests

    public function test_a_test_can_be_sent_to_another_laboratory_and_tracked_until_it_is_back(): void
    {
        [, $item] = $this->received($this->hb);
        $this->as($this->nurse)->postJson("/api/v1/lab-request-items/{$item}/outsource", ['lab_name' => 'Reference Lab Ikeja'])->assertForbidden();
        $o = $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/outsource", ['lab_name' => 'Reference Lab Ikeja', 'tracking_ref' => 'TRK-55', 'expected_back_on' => now()->addDays(3)->toDateString()])->assertCreated()->json('data');
        $this->assertSame('sent', $o['status']);
        $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/outsource", ['lab_name' => 'Another lab'])->assertStatus(409)->assertJsonPath('error.code', 'already_outsourced');

        $this->assertCount(1, $this->as($this->sciA)->getJson('/api/v1/lab-outsourced?status=sent')->json('data'));
        $this->assertCount(0, $this->as($this->sciA)->getJson('/api/v1/lab-outsourced?overdue=1')->json('data'));
        DB::table('lab_outsourced')->update(['expected_back_on' => now()->subDay()->toDateString()]);
        $late = $this->as($this->sciA)->getJson('/api/v1/lab-outsourced?overdue=1')->json('data');
        $this->assertCount(1, $late);
        $this->assertTrue($late[0]['overdue']);
        $this->assertSame([], $this->as($this->sciF2)->getJson('/api/v1/lab-outsourced')->json('data'));
        $this->as($this->sciF2)->postJson("/api/v1/lab-outsourced/{$o['id']}/received")->assertNotFound();

        $this->as($this->sciA)->postJson("/api/v1/lab-outsourced/{$o['id']}/received")->assertOk()->assertJsonPath('data.status', 'received');
        $this->as($this->sciA)->postJson("/api/v1/lab-outsourced/{$o['id']}/received")->assertStatus(409);
        $this->enter($item, '14')->assertCreated();   // the outside report's values are then entered as usual
        $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/outsource", ['lab_name' => 'Late'])->assertStatus(409)->assertJsonPath('error.code', 'cannot_outsource');
    }

    public function test_a_send_out_can_be_cancelled_and_the_test_sent_again(): void
    {
        [, $item] = $this->received($this->hb);
        $o = $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/outsource", ['lab_name' => 'Lab one'])->json('data.id');
        $this->as($this->sciA)->postJson("/api/v1/lab-outsourced/{$o}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/outsource", ['lab_name' => 'Lab two'])->assertCreated();
        $this->assertSame(2, DB::table('lab_outsourced')->count());
    }

    // ------------------------------------------------------------ analyser staging

    private function instrument(): string
    {
        return $this->as($this->sciA)->postJson('/api/v1/lab-instruments', ['facility_id' => $this->f1->id, 'code' => 'HAEM-1', 'name' => 'Haematology analyser'])->assertCreated()->json('data.id');
    }

    public function test_instrument_results_are_staged_matched_and_not_yet_patient_results(): void
    {
        $inst = $this->instrument();
        [, $item, $samples] = $this->received($this->hb);
        $acc = $samples[0]['accession_number'];
        $at = now()->subMinutes(5)->toIso8601String();

        $res = $this->as($this->sciA)->postJson("/api/v1/lab-instruments/{$inst}/results", ['results' => [
            ['accession_number' => $acc, 'parameter_code' => 'HB', 'value' => '13.4', 'unit' => 'g/dL', 'measured_at' => $at],
            ['accession_number' => 'ACC-NOPE', 'parameter_code' => 'HB', 'value' => '9.9', 'measured_at' => $at],
            ['accession_number' => $acc, 'parameter_code' => 'XYZ', 'value' => '1', 'measured_at' => $at],
        ]])->assertCreated()->json('data');
        $this->assertSame(['staged' => 1, 'unmatched' => 2, 'duplicates' => 0], $res);
        $again = $this->as($this->sciA)->postJson("/api/v1/lab-instruments/{$inst}/results", ['results' => [['accession_number' => $acc, 'parameter_code' => 'HB', 'value' => '13.4', 'measured_at' => $at]]])->json('data');
        $this->assertSame(1, $again['duplicates'], 'The middleware sending it twice does not stage it twice.');

        $this->assertSame(0, DB::table('lab_results')->count(), 'Nothing is a patient result yet.');
        $this->assertSame('pending', DB::table('lab_request_items')->where('id', $item)->value('status'));
        $this->assertStringNotContainsString('13.4', (string) DB::table('lab_instrument_results')->where('status', 'pending')->value('value'), 'Encrypted at rest.');
        $this->assertCount(1, $this->as($this->sciA)->getJson('/api/v1/lab-instrument-results')->json('data'));
        $this->assertCount(2, $this->as($this->sciA)->getJson('/api/v1/lab-instrument-results?status=unmatched')->json('data'));
        $this->as($this->doctor)->getJson('/api/v1/lab-instrument-results')->assertForbidden();
        $this->as($this->sciF2)->postJson("/api/v1/lab-instruments/{$inst}/results", ['results' => [['accession_number' => $acc, 'parameter_code' => 'HB', 'value' => '1']]])->assertNotFound();
    }

    public function test_accepting_staged_results_enters_them_through_the_normal_path_and_never_verifies(): void
    {
        $inst = $this->instrument();
        [, $item, $samples] = $this->received($this->hb);
        $this->as($this->sciA)->postJson("/api/v1/lab-instruments/{$inst}/results", ['results' => [['accession_number' => $samples[0]['accession_number'], 'parameter_code' => 'HB', 'value' => '17.2']]])->assertCreated();
        $id = $this->as($this->sciA)->getJson('/api/v1/lab-instrument-results')->json('data.0.id');

        $out = $this->as($this->sciB)->postJson('/api/v1/lab-instrument-results/accept', ['ids' => [$id]])->assertOk()->json('data');
        $this->assertSame([$item], $out['entered']);
        $this->assertSame('resulted', DB::table('lab_request_items')->where('id', $item)->value('status'), 'Accepting is entry, not verification.');
        $this->assertSame('high', DB::table('lab_results')->where('request_item_id', $item)->value('flag'), 'The laboratory\'s own range still applies.');
        $this->assertSame($this->sciB->id, (int) DB::table('lab_results')->where('request_item_id', $item)->value('entered_by'));
        $this->assertSame('accepted', DB::table('lab_instrument_results')->where('id', $id)->value('status'));
        $this->verify($item, [], $this->sciB)->assertStatus(403);   // the person who accepted it cannot verify it
        $this->verify($item, [], $this->sciA)->assertOk();
    }

    public function test_acceptance_reports_a_failed_qc_or_an_incomplete_set_instead_of_entering_anything(): void
    {
        $inst = $this->instrument();
        [, $item, $samples] = $this->received($this->hb);
        $this->as($this->sciA)->postJson("/api/v1/lab-instruments/{$inst}/results", ['results' => [['accession_number' => $samples[0]['accession_number'], 'parameter_code' => 'HB', 'value' => '13']]])->assertCreated();
        $id = $this->as($this->sciA)->getJson('/api/v1/lab-instrument-results')->json('data.0.id');

        $this->as($this->sciA)->postJson('/api/v1/lab-quality-controls', ['facility_id' => $this->f1->id, 'parameter_id' => $this->hbParam, 'level' => 'normal', 'measured_value' => 99, 'acceptable_low' => 10, 'acceptable_high' => 12])->assertCreated();
        $out = $this->as($this->sciA)->postJson('/api/v1/lab-instrument-results/accept', ['ids' => [$id]])->assertOk()->json('data');
        $this->assertSame([], $out['entered']);
        $this->assertSame('qc_failed', $out['problems'][0]['code']);
        $this->assertSame('pending', DB::table('lab_instrument_results')->where('id', $id)->value('status'), 'It stays staged.');
        $this->assertSame(0, DB::table('lab_results')->count());

        // a test with two parameters needs both
        $two = $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'FBC', 'name' => 'Blood count', 'specimen_type' => 'serum'])->json('data.id');
        $this->as($this->sciA)->postJson("/api/v1/lab-tests/{$two}/parameters", ['code' => 'WBC', 'name' => 'White cells'])->assertCreated();
        $this->as($this->sciA)->postJson("/api/v1/lab-tests/{$two}/parameters", ['code' => 'PLT', 'name' => 'Platelets'])->assertCreated();
        [, , $s2] = $this->received($two);
        $this->as($this->sciA)->postJson("/api/v1/lab-instruments/{$inst}/results", ['results' => [['accession_number' => $s2[0]['accession_number'], 'parameter_code' => 'WBC', 'value' => '6']]])->assertCreated();
        $wbc = $this->as($this->sciA)->getJson('/api/v1/lab-instrument-results')->json('data');
        $wbcId = collect($wbc)->firstWhere('parameter_code', 'WBC')['id'];
        $partial = $this->as($this->sciA)->postJson('/api/v1/lab-instrument-results/accept', ['ids' => [$wbcId]])->json('data');
        $this->assertSame('incomplete_results', $partial['problems'][0]['code']);
        $this->assertSame(['PLT'], $partial['problems'][0]['missing']);
    }

    public function test_a_staged_value_can_be_rejected_and_an_instrument_can_be_switched_off(): void
    {
        $inst = $this->instrument();
        [, , $samples] = $this->received($this->hb);
        $this->as($this->sciA)->postJson("/api/v1/lab-instruments/{$inst}/results", ['results' => [['accession_number' => $samples[0]['accession_number'], 'parameter_code' => 'HB', 'value' => '2']]])->assertCreated();
        $id = $this->as($this->sciA)->getJson('/api/v1/lab-instrument-results')->json('data.0.id');
        $this->as($this->sciA)->postJson("/api/v1/lab-instrument-results/{$id}/reject", ['reason' => 'x'])->assertStatus(422);
        $this->as($this->sciA)->postJson("/api/v1/lab-instrument-results/{$id}/reject", ['reason' => 'Instrument flagged a clot'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->as($this->sciA)->postJson("/api/v1/lab-instrument-results/{$id}/reject", ['reason' => 'Instrument flagged a clot'])->assertStatus(409);

        $this->as($this->sciA)->patchJson("/api/v1/lab-instruments/{$inst}", ['is_active' => false])->assertOk();
        $this->as($this->sciA)->postJson("/api/v1/lab-instruments/{$inst}/results", ['results' => [['accession_number' => 'A', 'parameter_code' => 'HB', 'value' => '1']]])->assertStatus(409);
        $this->as($this->sciA)->postJson('/api/v1/lab-instruments', ['facility_id' => $this->f1->id, 'code' => 'HAEM-1', 'name' => 'dup'])->assertStatus(422);
        $this->as($this->doctor)->postJson('/api/v1/lab-instruments', ['facility_id' => $this->f1->id, 'code' => 'X', 'name' => 'x'])->assertForbidden();
    }
}
