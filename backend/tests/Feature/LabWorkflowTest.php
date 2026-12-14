<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Lab ordering (numbers, panels, duplicates, adding and cancelling tests, due times) and results (comments, patient history, richer report). */
class LabWorkflowTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $doctor;

    private $doctor2;

    private $nurse;

    private $sciA;

    private $sciB;

    private $patient;

    private string $hb;

    private string $hbParam;

    private string $mp;

    private string $mpParam;

    private string $glu;

    protected function setUp(): void
    {
        parent::setUp();
        config(['salora.lab.qc_required' => false]);
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Lab Workflow Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->doctor2 = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->sciA = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        $this->sciB = $this->member($this->org, 'Laboratory Scientist', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1, ['sex' => 'female', 'date_of_birth' => now()->subYears(30)->format('Y-m-d')]);

        $this->hb = $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'HB', 'name' => 'Haemoglobin', 'specimen_type' => 'blood', 'price_minor' => 150000, 'turnaround_hours' => 4])->json('data.id');
        $this->hbParam = $this->as($this->sciA)->postJson("/api/v1/lab-tests/{$this->hb}/parameters", ['code' => 'HB', 'name' => 'Haemoglobin', 'unit' => 'g/dL'])->json('data.id');
        $this->as($this->sciA)->postJson("/api/v1/lab-parameters/{$this->hbParam}/ranges", ['sex' => 'any', 'low' => 12, 'high' => 16, 'critical_low' => 7, 'critical_high' => 20])->assertCreated();
        $this->mp = $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'MP', 'name' => 'Malaria parasite', 'specimen_type' => 'blood', 'price_minor' => 80000])->json('data.id');
        $this->mpParam = $this->as($this->sciA)->postJson("/api/v1/lab-tests/{$this->mp}/parameters", ['code' => 'MP', 'name' => 'Malaria parasite', 'result_type' => 'option', 'options' => ['Not seen', 'Seen +']])->json('data.id');
        $this->glu = $this->as($this->sciA)->postJson('/api/v1/lab-tests', ['code' => 'GLU', 'name' => 'Glucose', 'specimen_type' => 'serum'])->json('data.id');
        $this->as($this->sciA)->postJson("/api/v1/lab-tests/{$this->glu}/parameters", ['code' => 'GLU', 'name' => 'Glucose', 'unit' => 'mmol/L']);
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function encounter($patient = null): string
    {
        return $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => ($patient ?? $this->patient)->id, 'facility_id' => $this->f1->id])->assertCreated()->json('data.id');
    }

    private function order(array $body = [], ?string $enc = null)
    {
        return $this->as($this->doctor)->postJson('/api/v1/lab-requests', $body + ['patient_id' => $this->patient->id, 'encounter_id' => $enc ?? $this->encounter(), 'test_ids' => [$this->hb]]);
    }

    private function receive(string $requestId): void
    {
        foreach ($this->as($this->nurse)->postJson("/api/v1/lab-requests/{$requestId}/samples")->assertCreated()->json('data') as $s) {
            $this->as($this->sciA)->postJson("/api/v1/lab-samples/{$s['id']}/receive")->assertOk();
        }
    }

    private function enterHb(string $item, string $value = '13.2', array $extra = [])
    {
        return $this->as($this->sciA)->postJson("/api/v1/lab-request-items/{$item}/results", ['results' => [['parameter_id' => $this->hbParam, 'value' => $value] + $extra]]);
    }

    /** Order HB, take the sample, enter and verify. Returns [requestId, itemId]. */
    private function verifiedHb(string $value = '13.2', $patient = null, array $extra = []): array
    {
        $res = $this->order(['patient_id' => ($patient ?? $this->patient)->id] + $extra, $this->encounter($patient))->assertCreated();
        $rid = $res->json('data.id');
        $item = $res->json('data.items.0.id');
        $this->receive($rid);
        $this->enterHb($item, $value)->assertCreated();
        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved'])->assertOk();

        return [$rid, $item];
    }

    // ------------------------------------------------------------ ordering

    public function test_requests_are_numbered_and_each_test_gets_a_due_time(): void
    {
        $a = $this->order()->assertCreated();
        $b = $this->order(['test_ids' => [$this->mp]])->assertCreated();
        $this->assertSame('LAB-000001', $a->json('data.request_number'));
        $this->assertSame('LAB-000002', $b->json('data.request_number'));

        $due = \Carbon\Carbon::parse($a->json('data.items.0.due_at'));
        $this->assertTrue($due->between(now()->addHours(3)->addMinutes(55), now()->addHours(4)->addMinutes(5)), 'HB has a 4 hour turnaround.');
        $this->assertNull($b->json('data.items.0.due_at'), 'A test with no turnaround has no due time.');
        $this->assertFalse($a->json('data.items.0.overdue'));
    }

    public function test_panels_are_authored_by_the_lab_and_expand_when_ordered(): void
    {
        $this->as($this->doctor)->postJson('/api/v1/lab-panels', ['code' => 'FEVER', 'name' => 'Fever screen', 'test_ids' => [$this->hb, $this->mp]])->assertForbidden();
        $panel = $this->as($this->sciA)->postJson('/api/v1/lab-panels', ['code' => 'FEVER', 'name' => 'Fever screen', 'test_ids' => [$this->hb, $this->mp]])->assertCreated()->json('data');
        $this->assertCount(2, $panel['tests']);
        $this->as($this->sciA)->postJson('/api/v1/lab-panels', ['code' => 'FEVER', 'name' => 'Again', 'test_ids' => [$this->hb]])->assertStatus(422);
        $this->as($this->sciA)->postJson('/api/v1/lab-panels', ['code' => 'BAD', 'name' => 'Bad', 'test_ids' => ['nope']])->assertStatus(422);

        // the panel plus a test it already contains and one it does not: one line per test
        $res = $this->order(['test_ids' => [$this->hb, $this->glu], 'panel_ids' => [$panel['id']]])->assertCreated();
        $this->assertEqualsCanonicalizing(['Haemoglobin', 'Malaria parasite', 'Glucose'], array_column($res->json('data.items'), 'test'));
        $this->assertCount(1, $this->as($this->doctor)->getJson('/api/v1/lab-panels')->json('data'));

        // a retired panel cannot be ordered, and a retired test inside a panel is refused
        $this->as($this->sciA)->patchJson("/api/v1/lab-panels/{$panel['id']}", ['is_active' => false])->assertOk();
        $this->assertCount(0, $this->as($this->doctor)->getJson('/api/v1/lab-panels')->json('data'));
        $this->order(['test_ids' => null, 'panel_ids' => [$panel['id']]])->assertStatus(422);
        $this->order(['panel_ids' => ['missing']])->assertStatus(422);
        $this->order(['test_ids' => null, 'panel_ids' => null])->assertStatus(422);

        // changing a panel's tests does not rewrite requests already made
        $this->as($this->sciA)->patchJson("/api/v1/lab-panels/{$panel['id']}", ['is_active' => true, 'test_ids' => [$this->glu]])->assertOk()->assertJsonCount(1, 'data.tests');
        $this->assertCount(3, $this->as($this->doctor)->getJson('/api/v1/lab-requests/'.$res->json('data.id'))->json('data.items'));
    }

    public function test_ordering_a_test_already_on_order_needs_a_reason(): void
    {
        $first = $this->order()->assertCreated();
        $blocked = $this->order()->assertStatus(409)->assertJsonPath('error.code', 'duplicate_test');
        $this->assertSame($first->json('data.request_number'), $blocked->json('error.details.duplicates.0.request_number'));
        $this->order(['duplicate_override_reason' => 'too short'])->assertStatus(409);
        $this->assertSame(1, DB::table('lab_requests')->count());

        $id = $this->order(['duplicate_override_reason' => 'Repeat after transfusion; sample was haemolysed.'])->assertCreated()->json('data.id');
        $this->assertNotNull(DB::table('lab_requests')->where('id', $id)->value('duplicate_override_reason'));
        $this->assertStringNotContainsString('transfusion', (string) DB::table('lab_requests')->where('id', $id)->value('duplicate_override_reason'), 'Encrypted at rest.');
        $this->assertTrue(AuditLog::query()->where('action', 'lab_request.duplicate_override')->where('entity_id', $id)->exists());
        $this->order(['test_ids' => [$this->mp]])->assertCreated();   // a different test is unaffected

        // another patient is unaffected, and a cancelled order does not count
        $other = $this->makePatient($this->org, $this->f1);
        $this->order(['patient_id' => $other->id], $this->encounter($other))->assertCreated();
        $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$first->json('data.id')}/cancel", ['reason' => 'Ordered in error'])->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$id}/cancel", ['reason' => 'Ordered in error'])->assertOk();
        $this->order()->assertCreated();
    }

    public function test_a_completed_order_does_not_block_a_repeat(): void
    {
        $this->verifiedHb();
        $this->order()->assertCreated();
    }

    public function test_tests_can_be_added_to_an_open_request_only(): void
    {
        $res = $this->order()->assertCreated();
        $rid = $res->json('data.id');

        $added = $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$rid}/tests", ['test_ids' => [$this->mp]])->assertCreated();
        $this->assertCount(2, $added->json('data.items'));
        $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$rid}/tests", ['test_ids' => [$this->mp]])->assertStatus(422)->assertJsonPath('error.code', 'already_on_request');
        $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$rid}/tests", ['test_ids' => ['nope']])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/lab-requests/{$rid}/tests", ['test_ids' => [$this->glu]])->assertForbidden();
        $this->as($this->doctor2)->postJson("/api/v1/lab-requests/{$rid}/tests", ['test_ids' => [$this->glu]])->assertNotFound();
        $this->assertTrue(AuditLog::query()->where('action', 'lab_request.tests_added')->where('entity_id', $rid)->exists());

        // a test the patient has open on ANOTHER request needs the reason; this request's own tests are not counted against it
        $other = $this->order(['test_ids' => [$this->glu]])->assertCreated();
        $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$rid}/tests", ['test_ids' => [$this->glu]])->assertStatus(409)->assertJsonPath('error.code', 'duplicate_test');
        $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$rid}/tests", ['test_ids' => [$this->glu], 'duplicate_override_reason' => 'Second site needs its own sample.'])->assertCreated();
        $this->assertNotNull($other->json('data.id'));

        // the sample collection picks up the new specimen type (serum) as well
        $types = collect($this->as($this->nurse)->postJson("/api/v1/lab-requests/{$rid}/samples")->assertCreated()->json('data'))->pluck('specimen_type')->sort()->values()->all();
        $this->assertSame(['blood', 'serum'], $types);

        // a completed request is closed
        [$done] = $this->verifiedHb('14', null, ['duplicate_override_reason' => 'Fresh order needed for the closed-request check.']);
        $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$done}/tests", ['test_ids' => [$this->mp]])->assertStatus(409)->assertJsonPath('error.code', 'request_closed');
    }

    public function test_a_cancelled_test_can_be_put_back_on_the_request(): void
    {
        $res = $this->order(['test_ids' => [$this->hb, $this->mp]])->assertCreated();
        $rid = $res->json('data.id');
        $mpItem = collect($res->json('data.items'))->firstWhere('test_id', $this->mp)['id'];
        $this->as($this->doctor)->postJson("/api/v1/lab-request-items/{$mpItem}/cancel", ['reason' => 'Not needed'])->assertOk();
        $back = $this->as($this->doctor)->postJson("/api/v1/lab-requests/{$rid}/tests", ['test_ids' => [$this->mp]])->assertCreated()->json('data.items');
        $row = collect($back)->firstWhere('test_id', $this->mp);
        $this->assertSame('pending', $row['status']);
        $this->assertNull($row['cancel_reason']);
        $this->assertSame(2, DB::table('lab_request_items')->where('request_id', $rid)->count(), 'The same line is reused.');
    }

    public function test_one_test_can_be_cancelled_until_it_has_results_or_is_billed(): void
    {
        $res = $this->order(['test_ids' => [$this->hb, $this->mp]])->assertCreated();
        $rid = $res->json('data.id');
        $items = collect($res->json('data.items'))->pluck('id', 'test_id');

        $this->as($this->doctor)->postJson("/api/v1/lab-request-items/{$items[$this->mp]}/cancel", ['reason' => 'x'])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/lab-request-items/{$items[$this->mp]}/cancel", ['reason' => 'Not needed'])->assertForbidden();
        $this->as($this->doctor2)->postJson("/api/v1/lab-request-items/{$items[$this->mp]}/cancel", ['reason' => 'Not needed'])->assertNotFound();
        $after = $this->as($this->doctor)->postJson("/api/v1/lab-request-items/{$items[$this->mp]}/cancel", ['reason' => 'Not needed'])->assertOk();
        $this->assertSame('ordered', $after->json('data.status'));
        $this->as($this->doctor)->postJson("/api/v1/lab-request-items/{$items[$this->mp]}/cancel", ['reason' => 'Not needed'])->assertStatus(409)->assertJsonPath('error.code', 'cannot_cancel');
        $this->assertTrue(AuditLog::query()->where('action', 'lab_request_item.cancelled')->where('entity_id', $items[$this->mp])->exists());

        // once results exist the test stays
        $this->receive($rid);
        $this->enterHb($items[$this->hb])->assertCreated();
        $this->as($this->doctor)->postJson("/api/v1/lab-request-items/{$items[$this->hb]}/cancel", ['reason' => 'Changed mind'])->assertStatus(409)->assertJsonPath('error.code', 'cannot_cancel');

        // verifying the only live test completes the request even though the other was cancelled
        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$items[$this->hb]}/verify", ['outcome' => 'approved'])->assertOk();
        $this->assertSame('completed', DB::table('lab_requests')->where('id', $rid)->value('status'));
    }

    public function test_cancelling_every_test_cancels_the_request_and_cancelling_the_last_open_one_completes_it(): void
    {
        $res = $this->order()->assertCreated();
        $item = $res->json('data.items.0.id');
        $this->as($this->doctor)->postJson("/api/v1/lab-request-items/{$item}/cancel", ['reason' => 'Ordered by mistake'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame('Every test was cancelled.', DB::table('lab_requests')->where('id', $res->json('data.id'))->value('cancel_reason'));
    }

    public function test_cancelling_the_last_open_test_completes_a_request_with_verified_results(): void
    {
        $res = $this->order(['test_ids' => [$this->hb, $this->mp]])->assertCreated();
        $rid = $res->json('data.id');
        $items = collect($res->json('data.items'))->pluck('id', 'test_id');
        $this->receive($rid);
        $this->enterHb($items[$this->hb])->assertCreated();
        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$items[$this->hb]}/verify", ['outcome' => 'approved'])->assertOk();
        $this->assertSame('in_progress', DB::table('lab_requests')->where('id', $rid)->value('status'));

        $this->as($this->doctor)->postJson("/api/v1/lab-request-items/{$items[$this->mp]}/cancel", ['reason' => 'Not needed after all'])->assertOk()->assertJsonPath('data.status', 'completed');
    }

    public function test_a_test_on_an_invoice_cannot_be_cancelled_until_the_invoice_is_voided(): void
    {
        $accountant = $this->member($this->org, 'Accountant', [$this->f1->id]);
        $res = $this->order(['test_ids' => [$this->hb, $this->mp]])->assertCreated();
        $item = collect($res->json('data.items'))->firstWhere('test_id', $this->hb)['id'];
        $inv = $this->as($accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id])->assertCreated()->json('data.id');
        $this->as($accountant)->postJson("/api/v1/invoices/{$inv}/items", ['type' => 'lab_request_item', 'source_id' => $item])->assertCreated();

        $this->as($this->doctor)->postJson("/api/v1/lab-request-items/{$item}/cancel", ['reason' => 'Patient declined'])->assertStatus(409)->assertJsonPath('error.code', 'already_billed');
        $this->assertSame('pending', DB::table('lab_request_items')->where('id', $item)->value('status'));
    }

    public function test_requests_can_be_found_by_encounter_and_by_overdue_tests(): void
    {
        $enc = $this->encounter();
        $res = $this->order([], $enc)->assertCreated();
        $this->order(['test_ids' => [$this->mp]])->assertCreated();

        $this->assertCount(1, $this->as($this->doctor)->getJson("/api/v1/lab-requests?encounter_id={$enc}")->json('data'));
        $this->assertCount(0, $this->as($this->doctor)->getJson('/api/v1/lab-requests?overdue=1')->json('data'));

        DB::table('lab_request_items')->where('request_id', $res->json('data.id'))->update(['due_at' => now()->subHour()]);
        $overdue = $this->as($this->sciA)->getJson('/api/v1/lab-requests?overdue=1')->json('data');
        $this->assertSame([$res->json('data.id')], array_column($overdue, 'id'));
        $this->assertSame($res->json('data.request_number'), $overdue[0]['request_number']);
        $this->assertTrue($this->as($this->sciA)->getJson('/api/v1/lab-requests/'.$res->json('data.id'))->json('data.items.0.overdue'));

        // once verified it is no longer overdue
        $this->receive($res->json('data.id'));
        $this->enterHb($res->json('data.items.0.id'))->assertCreated();
        $this->as($this->sciB)->postJson('/api/v1/lab-request-items/'.$res->json('data.items.0.id').'/verify', ['outcome' => 'approved'])->assertOk();
        $this->assertCount(0, $this->as($this->sciA)->getJson('/api/v1/lab-requests?overdue=1')->json('data'));
    }

    // ------------------------------------------------------------ results

    public function test_a_result_can_carry_a_comment_that_is_encrypted_and_reported(): void
    {
        $res = $this->order()->assertCreated();
        $rid = $res->json('data.id');
        $item = $res->json('data.items.0.id');
        $this->receive($rid);
        $row = $this->enterHb($item, '9.1', ['comment' => 'Sample slightly haemolysed'])->assertCreated()->json('data.0');
        $this->assertSame('Sample slightly haemolysed', $row['comment']);
        $this->assertStringNotContainsString('haemolysed', (string) DB::table('lab_results')->where('id', $row['id'])->value('comment'));

        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved'])->assertOk();
        $this->assertSame('Sample slightly haemolysed', $this->as($this->doctor)->getJson("/api/v1/lab-requests/{$rid}/report")->json('data.tests.0.results.0.comment'));

        $fixed = $this->as($this->sciA)->postJson("/api/v1/lab-results/{$row['id']}/correct", ['value' => '9.4', 'reason' => 'Re-run on a fresh aliquot', 'comment' => 'Repeat on fresh sample'])->assertCreated();
        $this->assertSame('Repeat on fresh sample', $fixed->json('data.comment'));
        $this->assertSame(2, DB::table('lab_results')->where('request_item_id', $item)->count(), 'The original row is kept; the correction is a new row.');
    }

    public function test_the_report_identifies_the_patient_the_lab_and_who_verified_what(): void
    {
        $res = $this->order(['test_ids' => [$this->hb, $this->mp]])->assertCreated();
        $rid = $res->json('data.id');
        $item = collect($res->json('data.items'))->firstWhere('test_id', $this->hb)['id'];
        $this->receive($rid);
        $this->enterHb($item, '13.5')->assertCreated();

        $before = $this->as($this->doctor)->getJson("/api/v1/lab-requests/{$rid}/report")->assertOk()->json('data');
        $this->assertSame([], $before['tests'], 'Nothing is shown before verification.');
        $this->assertSame(['Haemoglobin', 'Malaria parasite'], collect($before['pending_tests'])->sort()->values()->all());

        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$item}/verify", ['outcome' => 'approved'])->assertOk();
        $report = $this->as($this->doctor)->getJson("/api/v1/lab-requests/{$rid}/report")->assertOk()->json('data');
        $this->assertSame('LAB-000001', $report['number']);
        $this->assertFalse($report['complete']);
        $this->assertSame($this->patient->mrn, $report['patient']['mrn']);
        $this->assertSame('female', $report['patient']['sex']);
        $this->assertSame('Lab Workflow Org', $report['laboratory']['organization']);
        $this->assertSame(['Malaria parasite'], $report['pending_tests']);
        $this->assertNotNull($report['tests'][0]['verified_by']);
        $this->assertNotNull($report['tests'][0]['verified_at']);
        $this->assertCount(1, $report['samples']);
        $this->assertNotNull($report['ordered_by']);
    }

    public function test_a_patients_verified_results_form_a_history_with_current_values_only(): void
    {
        [, $first] = $this->verifiedHb('11.0');
        $resultId = DB::table('lab_results')->where('request_item_id', $first)->value('id');
        $this->as($this->sciA)->postJson("/api/v1/lab-results/{$resultId}/correct", ['value' => '11.5', 'reason' => 'Transcription error'])->assertCreated();
        $this->as($this->sciB)->postJson("/api/v1/lab-request-items/{$first}/verify", ['outcome' => 'approved'])->assertOk();
        $this->verifiedHb('13.0', null, ['duplicate_override_reason' => 'Scheduled repeat to follow the trend.']);

        // an unverified result never appears
        $res = $this->order(['duplicate_override_reason' => 'Scheduled repeat to follow the trend.'])->assertCreated();
        $this->receive($res->json('data.id'));
        $this->enterHb($res->json('data.items.0.id'), '14.0')->assertCreated();

        $all = $this->as($this->doctor)->getJson("/api/v1/patients/{$this->patient->id}/lab-results")->assertOk()->json('data');
        $this->assertSame(['13.0', '11.5'], array_column($all, 'value'), 'Newest first, the corrected value only, no unverified result.');
        $this->assertSame('Haemoglobin', $all[0]['test']);
        $this->assertSame('LAB-000001', $all[1]['request_number']);
        $this->assertSame(11.5, $all[1]['numeric_value']);
        $this->assertSame('low', $all[1]['flag']);

        $series = $this->as($this->doctor)->getJson("/api/v1/patients/{$this->patient->id}/lab-results?parameter_id={$this->hbParam}")->json('data');
        $this->assertCount(2, $series);
        $this->assertCount(0, $this->as($this->doctor)->getJson("/api/v1/patients/{$this->patient->id}/lab-results?parameter_id={$this->mpParam}")->json('data'));
        $this->assertCount(0, $this->as($this->doctor)->getJson("/api/v1/patients/{$this->patient->id}/lab-results?from=".now()->addDay()->toDateString())->json('data'));
        $this->assertTrue(AuditLog::query()->where('action', 'lab_results.patient_history_viewed')->exists());

        $this->assertSame([], $this->as($this->doctor2)->getJson("/api/v1/patients/{$this->patient->id}/lab-results")->json('data'), 'Another facility sees none of it.');
        $nobody = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $this->as($nobody)->getJson("/api/v1/patients/{$this->patient->id}/lab-results")->assertForbidden();
    }
}
