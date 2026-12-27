<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Aggregate reports: operations, clinical and finance, facility scoping, permissions and CSV. */
class ReportsTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $doctor;

    private $manager;

    private $managerF2;

    private $nurse;

    private $accountant;

    private $cashier;

    private $patient;

    private $patient2;

    private string $bed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Report Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $admin = $this->member($this->org, 'Hospital Administrator', [$this->f1->id]);
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->manager = $this->member($this->org, 'Facility Manager', [$this->f1->id]);   // holds reports.view
        $this->managerF2 = $this->member($this->org, 'Facility Manager', [$this->f2->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->accountant = $this->member($this->org, 'Accountant', [$this->f1->id]);
        $this->cashier = $this->member($this->org, 'Cashier', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->patient2 = $this->makePatient($this->org, $this->f1);
        $this->inTenant($this->org, fn () => $this->patient->consents()->create(["type" => "data_sharing", "granted" => true, "granted_at" => now()]));
        $ward = $this->as($admin)->postJson('/api/v1/wards', ['facility_id' => $this->f1->id, 'name' => 'Medical', 'type' => 'general'])->json('data.id');
        $this->bed = $this->as($admin)->postJson("/api/v1/wards/{$ward}/beds", ['labels' => ['B1', 'B2', 'B3', 'B4']])->json('data.0.id');
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function encounterWithDiagnosis($patient, string $q): string
    {
        $enc = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $patient->id, 'facility_id' => $this->f1->id, 'type' => 'outpatient'])->assertCreated()->json('data.id');
        $cat = $this->as($this->doctor)->getJson("/api/v1/diagnoses?q={$q}")->json('data.0.id');
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/diagnoses", ['catalogue_id' => $cat])->assertCreated();

        return $enc;
    }

    public function test_the_clinical_report_counts_diagnoses_referrals_and_prescriptions_without_naming_anyone(): void
    {
        $e1 = $this->encounterWithDiagnosis($this->patient, 'hypertension');
        $this->encounterWithDiagnosis($this->patient2, 'hypertension');
        $this->encounterWithDiagnosis($this->patient, 'asthma');
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$e1}/referrals", ['to_name' => 'Cardiology clinic', 'specialty' => 'cardiology', 'urgency' => 'urgent', 'reason' => 'Uncontrolled hypertension'])->assertCreated();
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$e1}/prescriptions", ['items' => [['medication_name' => 'Amlodipine', 'dose' => '5 mg', 'route' => 'oral', 'frequency' => 'daily']]])->assertCreated();

        $r = $this->as($this->manager)->getJson('/api/v1/reports/clinical')->assertOk()->json('data');
        $this->assertSame('I10', $r['top_diagnoses'][0]['code']);
        $this->assertSame(2, $r['top_diagnoses'][0]['count']);
        $this->assertCount(2, $r['top_diagnoses']);
        $this->assertSame([['status' => 'issued', 'urgency' => 'urgent', 'count' => 1]], $r['referrals']);
        $this->assertSame([['status' => 'issued', 'count' => 1]], $r['prescriptions_by_status']);
        $json = json_encode($r);
        $this->assertStringNotContainsString($this->patient->mrn, $json);
        $this->assertStringNotContainsString('Uncontrolled', $json, 'No clinical text in a report.');
        $this->assertTrue(AuditLog::query()->where('action', 'report.clinical_viewed')->exists());
    }

    public function test_the_operations_report_covers_beds_stays_and_encounters(): void
    {
        $this->encounterWithDiagnosis($this->patient, 'hypertension');
        $adm = $this->as($this->nurse)->postJson('/api/v1/admissions', ['patient_id' => $this->patient->id, 'bed_id' => $this->bed, 'source' => 'direct', 'reason' => 'Observation'])->json('data.id');
        $second = $this->as($this->nurse)->postJson('/api/v1/admissions', ['patient_id' => $this->patient2->id, 'bed_id' => DB::table('beds')->where('label', 'B2')->value('id'), 'source' => 'direct', 'reason' => 'Observation'])->json('data.id');
        DB::table('admissions')->where('id', $second)->update(['admitted_at' => now()->subHours(50)]);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$second}/discharge", ['type' => 'discharged'])->assertOk();

        $r = $this->as($this->manager)->getJson('/api/v1/reports/operations')->assertOk()->json('data');
        $this->assertSame([['type' => 'outpatient', 'count' => 1]], $r['encounters_by_type']);
        $this->assertSame(4, $r['beds']['total']);
        $this->assertEquals(25.0, $r['beds']['occupancy_percent'], 'One of four beds is occupied (the discharged one is being cleaned).');
        $this->assertSame(2, $r['admissions']['admitted']);
        $this->assertSame(1, $r['admissions']['discharged']);
        $this->assertEquals(50.0, $r['admissions']['average_length_of_stay_hours']);
        $this->assertNull($r['emergency']['average_wait_to_treatment_minutes'], 'No cases, no average.');
        $this->assertNotNull($adm);
    }

    public function test_the_finance_report_adds_up_invoices_and_collections_and_needs_its_own_permission(): void
    {
        $inv = $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id])->json('data.id');
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/items", ['type' => 'manual', 'description' => 'Procedure', 'category' => 'procedure', 'unit_price_minor' => 1000000])->assertCreated();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/issue")->assertOk();
        $this->withHeader('Idempotency-Key', 'rep-pay-0001');
        $this->as($this->cashier)->postJson("/api/v1/invoices/{$inv}/payments", ['amount_minor' => 400000, 'method' => 'cash'])->assertCreated();

        $r = $this->as($this->accountant)->getJson('/api/v1/reports/finance')->assertOk()->json('data');
        $this->assertSame(1, $r['invoices']['issued']);
        $this->assertSame(1000000, $r['invoices']['invoiced_minor']);
        $this->assertSame([['category' => 'procedure', 'total_minor' => 1000000]], $r['revenue_by_category_minor']);
        $this->assertSame(400000, $r['collected_minor']);
        $this->assertSame(400000, $r['net_collected_minor']);
        $this->assertSame([['method' => 'cash', 'total_minor' => 400000]], $r['collected_by_method_minor']);

        $this->as($this->doctor)->getJson('/api/v1/reports/operations')->assertForbidden();   // clinicians do not hold reports.view
        $this->as($this->manager)->getJson('/api/v1/reports/finance')->assertForbidden();
        $this->as($this->cashier)->getJson('/api/v1/reports/finance')->assertForbidden();
        $this->as($this->cashier)->getJson('/api/v1/reports/operations')->assertForbidden();
    }

    public function test_reports_are_limited_to_the_callers_facilities_and_a_sensible_period(): void
    {
        $this->encounterWithDiagnosis($this->patient, 'hypertension');
        $other = $this->as($this->managerF2)->getJson('/api/v1/reports/clinical')->assertOk()->json('data');
        $this->assertSame([], $other['top_diagnoses']);
        $this->as($this->managerF2)->getJson("/api/v1/reports/clinical?facility_id={$this->f1->id}")->assertNotFound();
        $this->assertCount(1, $this->as($this->manager)->getJson("/api/v1/reports/clinical?facility_id={$this->f1->id}")->json('data.top_diagnoses'));

        $this->as($this->manager)->getJson('/api/v1/reports/clinical?from=2020-01-01&to=2023-01-01')->assertStatus(422);
        $this->as($this->manager)->getJson('/api/v1/reports/clinical?from=2026-02-01&to=2026-01-01')->assertStatus(422);
        $future = $this->as($this->manager)->getJson('/api/v1/reports/clinical?from='.now()->addDays(10)->toDateString().'&to='.now()->addDays(20)->toDateString())->json('data');
        $this->assertSame([], $future['top_diagnoses'], 'A period with nothing in it is empty.');
    }

    public function test_a_report_can_be_downloaded_as_csv_that_spreadsheets_cannot_run(): void
    {
        $this->encounterWithDiagnosis($this->patient, 'hypertension');
        $res = $this->as($this->manager)->get('/api/v1/reports/clinical?format=csv', ['Accept' => 'text/csv'])->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="clinical-report-', $res->headers->get('Content-Disposition'));
        $body = $res->getContent();
        $this->assertStringStartsWith("\u{FEFF}\"Section\",\"Item\",\"Figure\",\"Value\"\n", $body);
        $this->assertStringContainsString("\"Top diagnoses\",\"I10\",\"Count\",\"1\"\n", $body);

        $csv = new \ReflectionMethod(\App\Http\Controllers\Api\V1\ReportController::class, 'csv');
        $csv->setAccessible(true);
        $out = $csv->invoke(app(\App\Http\Controllers\Api\V1\ReportController::class), ['a' => ['x' => '=HYPERLINK("http://evil")', 'y' => '+1+1', 'z' => 'ok']]);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://evil\"\")\"", $out);
        $this->assertStringContainsString("\"'+1+1\"", $out);
        $this->assertStringContainsString('"ok"', $out);
        $money = $csv->invoke(app(\App\Http\Controllers\Api\V1\ReportController::class), ['collected_minor' => 1250050, 'collected_by_method_minor' => [['method' => 'cash', 'total_minor' => 1250050]]]);
        $this->assertStringContainsString("\"Report\",\"\",\"Collected (NGN)\",\"12500.50\"\n", $money);
        $this->assertStringContainsString("\"Collected by method\",\"cash\",\"Total (NGN)\",\"12500.50\"\n", $money);
    }

    public function test_a_report_has_the_days_before_and_how_it_went_day_by_day(): void
    {
        // Three visits in the first week of March, one of them half an hour after midnight in Lagos: in UTC that is still the day before. Two in the days before.
        foreach (['2026-03-01 09:00', '2026-03-02 23:30', '2026-03-07 12:00', '2026-02-23 10:00', '2026-02-28 22:30', '2026-02-28 23:30'] as $n => $at) {
            $id = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id, 'type' => 'outpatient'])->assertCreated()->json('data.id');
            DB::table('encounters')->where('id', $id)->update(['started_at' => $at, 'status' => 'completed']);
        }
        $r = $this->as($this->manager)->getJson('/api/v1/reports/operations?from=2026-03-01&to=2026-03-07')->assertOk()->json('data');
        $this->assertSame([['type' => 'outpatient', 'count' => 4]], $r['encounters_by_type'], 'The one at 23:30 UTC on 28 February was on 1 March for the hospital.');
        $this->assertSame(['2026-02-22', '2026-02-28', 2], [$r['previous']['from'], $r['previous']['to'], $r['previous']['visits']]);
        $this->assertSame(['2026-03-01' => 2, '2026-03-02' => 0, '2026-03-03' => 1, '2026-03-04' => 0, '2026-03-05' => 0, '2026-03-06' => 0, '2026-03-07' => 1], array_column($r['over_time'], 'visits', 'from'));
        $this->assertSame(0, $r['over_time'][0]['appointments']);

        $weeks = $this->as($this->manager)->getJson('/api/v1/reports/operations?from=2026-02-01&to=2026-05-01')->json('data.over_time');
        $this->assertSame([['2026-02-01', '2026-02-01', 0], ['2026-02-02', '2026-02-08', 0]], array_map(fn ($s) => [$s['from'], $s['to'], $s['visits']], array_slice($weeks, 0, 2)), 'Weeks begin on Monday.');
        $this->assertSame([6, '2026-05-01'], [array_sum(array_column($weeks, 'visits')), end($weeks)['to']]);
        $months = $this->as($this->manager)->getJson('/api/v1/reports/operations?from=2025-06-15&to=2026-06-14')->json('data.over_time');
        $this->assertSame(['2025-06-15', '2025-06-30', 13], [$months[0]['from'], $months[0]['to'], count($months)]);
        $this->assertSame(['2026-02-01' => 2, '2026-03-01' => 4], array_filter(array_column($months, 'visits', 'from')));
    }

    public function test_money_and_care_are_compared_too(): void
    {
        $enc = $this->encounterWithDiagnosis($this->patient, 'hypertension');
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/prescriptions", ['items' => [['medication_name' => 'Amlodipine', 'dose' => '5 mg', 'route' => 'oral', 'frequency' => 'daily']]])->assertCreated();
        foreach ([[1000000, 400000, 'rep-pay-0002', 0], [600000, 600000, 'rep-pay-0003', 30]] as [$price, $paid, $key, $ago]) {
            $inv = $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id])->json('data.id');
            $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/items", ['type' => 'manual', 'description' => 'Procedure', 'category' => 'procedure', 'unit_price_minor' => $price])->assertCreated();
            $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/issue")->assertOk();
            $this->withHeader('Idempotency-Key', $key);
            $this->as($this->cashier)->postJson("/api/v1/invoices/{$inv}/payments", ['amount_minor' => $paid, 'method' => 'cash'])->assertCreated();
            DB::table('invoices')->where('id', $inv)->update(['issued_at' => now()->subDays($ago)]);
        }
        $r = $this->as($this->accountant)->getJson('/api/v1/reports/finance')->assertOk()->json('data');
        $this->assertSame([1000000, 600000], [$r['invoices']['invoiced_minor'], $r['previous']['invoiced_minor']]);
        $this->assertSame([30, 1000000, 1000000], [count($r['over_time']), end($r['over_time'])['invoiced_minor'], end($r['over_time'])['collected_minor']]);

        $this->assertSame([], $this->as($this->managerF2)->getJson('/api/v1/reports/operations')->json('data.encounters_by_type'));
        $this->assertSame(0, array_sum(array_column($this->as($this->managerF2)->getJson('/api/v1/reports/operations')->json('data.over_time'), 'visits')), 'Nor in the numbers over time.');
        $care = $this->as($this->manager)->getJson('/api/v1/reports/clinical')->json('data');
        $this->assertSame([1, 0], [array_sum(array_column($care['over_time'], 'prescriptions')), $care['previous']['prescriptions']]);
    }
}
