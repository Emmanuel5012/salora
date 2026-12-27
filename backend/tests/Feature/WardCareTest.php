<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Bed-day charges and their billing, ward rounds, and ward handover. */
class WardCareTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $admin;

    private $doctor;

    private $doctor2;

    private $nurse;

    private $nurse2;

    private $accountant;

    private $patient;

    private $patient2;

    private string $wardA;

    private string $wardB;

    private string $bedA1;

    private string $bedA2;

    private string $bedB1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Ward Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->admin = $this->member($this->org, 'Hospital Administrator', [$this->f1->id]);
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->doctor2 = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->nurse2 = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->accountant = $this->member($this->org, 'Accountant', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->patient2 = $this->makePatient($this->org, $this->f1);

        $this->wardA = $this->as($this->admin)->postJson('/api/v1/wards', ['facility_id' => $this->f1->id, 'name' => 'Male Medical', 'type' => 'general', 'daily_rate_minor' => 1000000])->assertCreated()->json('data.id');
        $this->wardB = $this->as($this->admin)->postJson('/api/v1/wards', ['facility_id' => $this->f1->id, 'name' => 'ICU', 'type' => 'icu', 'daily_rate_minor' => 3000000])->assertCreated()->json('data.id');
        $a = $this->as($this->admin)->postJson("/api/v1/wards/{$this->wardA}/beds", ['labels' => ['A1', 'A2']])->json('data');
        $this->bedA1 = $a[0]['id'];
        $this->bedA2 = $a[1]['id'];
        $this->bedB1 = $this->as($this->admin)->postJson("/api/v1/wards/{$this->wardB}/beds", ['labels' => ['B1']])->json('data.0.id');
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

    private function admit($patient, string $bed): string
    {
        return $this->as($this->nurse)->postJson('/api/v1/admissions', ['patient_id' => $patient->id, 'bed_id' => $bed, 'source' => 'direct', 'reason' => 'Observation'])->assertCreated()->json('data.id');
    }

    private function rates(string $adm): array
    {
        return DB::table('bed_day_charges')->where('admission_id', $adm)->orderBy('charge_date')->pluck('rate_minor')->map(fn ($r) => (int) $r)->all();
    }

    // ------------------------------------------------------------ bed-day charges

    public function test_each_calendar_day_of_a_stay_is_charged_once_at_the_ward_rate(): void
    {
        $adm = $this->admit($this->patient, $this->bedA1);
        DB::table('admissions')->where('id', $adm)->update(['admitted_at' => now()->subDays(3)]);

        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/bed-days/accrue")->assertOk()->assertJsonPath('data.accrued', 4);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/bed-days/accrue")->assertOk()->assertJsonPath('data.accrued', 0);
        $this->assertSame([1000000, 1000000, 1000000, 1000000], $this->rates($adm));

        $view = $this->as($this->nurse)->getJson("/api/v1/admissions/{$adm}/bed-days")->assertOk()->json('data');
        $this->assertSame(4, $view['days']);
        $this->assertSame(4000000, $view['total_minor']);
        $this->assertSame(4, $view['unbilled_days']);
        $this->as($this->doctor2)->getJson("/api/v1/admissions/{$adm}/bed-days")->assertNotFound();
    }

    public function test_the_day_of_discharge_is_not_charged_but_a_same_day_stay_is_one_day(): void
    {
        $adm = $this->admit($this->patient, $this->bedA1);
        DB::table('admissions')->where('id', $adm)->update(['admitted_at' => now()->subDays(2)]);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/discharge", ['type' => 'discharged'])->assertOk();
        $this->assertCount(2, $this->rates($adm), 'Two days ago and yesterday; not today.');

        $same = $this->admit($this->patient2, $this->bedA2);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$same}/discharge", ['type' => 'discharged'])->assertOk();
        $this->assertSame([1000000], $this->rates($same), 'The minimum is one day.');
    }

    public function test_a_transfer_keeps_earlier_days_at_the_old_rate(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-10 10:00:00'));
        $adm = $this->admit($this->patient, $this->bedA1);
        Carbon::setTestNow(Carbon::parse('2026-06-11 09:00:00'));
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/transfer", ['bed_id' => $this->bedB1])->assertOk();
        $this->assertSame([1000000, 1000000], $this->rates($adm), 'Both days so far are at the first ward rate.');

        Carbon::setTestNow(Carbon::parse('2026-06-13 08:00:00'));
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/bed-days/accrue")->assertOk()->assertJsonPath('data.accrued', 2);
        $this->assertSame([1000000, 1000000, 3000000, 3000000], $this->rates($adm));
    }

    public function test_days_in_an_unpriced_ward_are_never_back_charged(): void
    {
        $free = $this->as($this->admin)->postJson('/api/v1/wards', ['facility_id' => $this->f1->id, 'name' => 'Day ward', 'type' => 'general'])->json('data.id');
        $bed = $this->as($this->admin)->postJson("/api/v1/wards/{$free}/beds", ['labels' => ['D1']])->json('data.0.id');
        $adm = $this->admit($this->patient, $bed);
        DB::table('admissions')->where('id', $adm)->update(['admitted_at' => now()->subDays(1)]);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/bed-days/accrue")->assertOk();
        $this->assertSame([0, 0], $this->rates($adm));

        $this->as($this->admin)->patchJson("/api/v1/wards/{$free}", ['daily_rate_minor' => 500000])->assertOk();
        Carbon::setTestNow(now()->addDay());
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/bed-days/accrue")->assertOk();
        $this->assertSame([0, 0, 500000], $this->rates($adm), 'Only the new day carries the new rate.');
        $this->assertSame(1, $this->as($this->nurse)->getJson("/api/v1/admissions/{$adm}/bed-days")->json('data.unbilled_days'));
        $this->assertSame(2, $this->as($this->nurse)->getJson("/api/v1/admissions/{$adm}/bed-days")->json('data.unpriced_days'));
    }

    public function test_the_daily_command_accrues_for_everyone_admitted(): void
    {
        $adm = $this->admit($this->patient, $this->bedA1);
        DB::table('admissions')->where('id', $adm)->update(['admitted_at' => now()->subDays(1)]);
        $this->artisan('admissions:accrue-bed-days')->assertSuccessful();
        $this->assertCount(2, $this->rates($adm));
        $this->artisan('admissions:accrue-bed-days')->assertSuccessful();
        $this->assertCount(2, $this->rates($adm), 'Running it twice adds nothing.');
    }

    public function test_bed_days_are_billed_on_an_invoice_once_and_freed_again_if_the_line_goes(): void
    {
        $adm = $this->admit($this->patient, $this->bedA1);
        DB::table('admissions')->where('id', $adm)->update(['admitted_at' => now()->subDays(2)]);
        $inv = $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id])->assertCreated()->json('data.id');

        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/bed-days/bill", ['invoice_id' => $inv])->assertForbidden();
        $ok = $this->as($this->accountant)->postJson("/api/v1/admissions/{$adm}/bed-days/bill", ['invoice_id' => $inv])->assertOk();
        $this->assertSame(3000000, $ok->json('data.total_minor'));
        $item = DB::table('invoice_items')->where('invoice_id', $inv)->first();
        $this->assertSame('bed', $item->category);
        $this->assertEquals(3, $item->quantity);
        $this->assertStringContainsString('Male Medical (3 days', $item->description);
        $this->assertSame(0, $this->as($this->nurse)->getJson("/api/v1/admissions/{$adm}/bed-days")->json('data.unbilled_days'));

        $this->as($this->accountant)->postJson("/api/v1/admissions/{$adm}/bed-days/bill", ['invoice_id' => $inv])->assertStatus(409)->assertJsonPath('error.code', 'nothing_to_bill');

        // take the line off the draft: the days are billable again; then issue, void, and they are billable again too
        $this->as($this->accountant)->deleteJson("/api/v1/invoices/{$inv}/items/{$item->id}")->assertOk();
        $this->as($this->accountant)->postJson("/api/v1/admissions/{$adm}/bed-days/bill", ['invoice_id' => $inv])->assertOk();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/issue")->assertOk();
        $this->as($this->accountant)->postJson("/api/v1/invoices/{$inv}/void", ['reason' => 'Raised on the wrong visit'])->assertOk();
        $this->assertSame(3, $this->as($this->nurse)->getJson("/api/v1/admissions/{$adm}/bed-days")->json('data.unbilled_days'));
    }

    public function test_a_stay_billed_in_two_ward_rates_gets_a_line_for_each(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-10 10:00:00'));
        $adm = $this->admit($this->patient, $this->bedA1);
        Carbon::setTestNow(Carbon::parse('2026-06-11 09:00:00'));
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/transfer", ['bed_id' => $this->bedB1])->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-06-12 09:00:00'));
        $inv = $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id])->json('data.id');
        $this->as($this->accountant)->postJson("/api/v1/admissions/{$adm}/bed-days/bill", ['invoice_id' => $inv])->assertOk();
        $lines = DB::table('invoice_items')->where('invoice_id', $inv)->orderBy('unit_price_minor')->get();
        $this->assertCount(2, $lines);
        $this->assertSame([2000000, 3000000], [(int) $lines[0]->line_total_minor, (int) $lines[1]->line_total_minor]);
    }

    public function test_only_the_patients_own_invoice_at_the_same_facility_can_take_the_days(): void
    {
        $adm = $this->admit($this->patient, $this->bedA1);
        $other = $this->as($this->accountant)->postJson('/api/v1/invoices', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient2->id])->json('data.id');
        $this->as($this->accountant)->postJson("/api/v1/admissions/{$adm}/bed-days/bill", ['invoice_id' => $other])->assertStatus(404)->assertJsonPath('error.code', 'source_not_found');
        $this->assertSame(0, DB::table('invoice_items')->count());
    }

    public function test_the_database_allows_one_charge_per_day(): void
    {
        $adm = $this->admit($this->patient, $this->bedA1);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$adm}/bed-days/accrue")->assertOk();
        $row = (array) DB::table('bed_day_charges')->first();
        $row['id'] = (string) \Illuminate\Support\Str::ulid();
        $this->expectException(QueryException::class);
        DB::table('bed_day_charges')->insert($row);
    }

    // ------------------------------------------------------------ ward rounds

    public function test_a_round_records_who_was_seen_and_reports_who_was_not(): void
    {
        $a1 = $this->admit($this->patient, $this->bedA1);
        $a2 = $this->admit($this->patient2, $this->bedA2);

        $this->as($this->admin)->postJson("/api/v1/wards/{$this->wardA}/rounds")->assertForbidden();
        $this->as($this->doctor2)->postJson("/api/v1/wards/{$this->wardA}/rounds")->assertNotFound();
        $round = $this->as($this->doctor)->postJson("/api/v1/wards/{$this->wardA}/rounds")->assertCreated()->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/wards/{$this->wardA}/rounds")->assertStatus(409)->assertJsonPath('error.code', 'round_open');

        $entry = $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/entries", ['admission_id' => $a1, 'note' => 'Afebrile, eating well', 'plan' => 'Continue antibiotics', 'needs_review' => true])->assertCreated();
        $this->assertSame('Afebrile, eating well', $entry->json('data.note'));
        $this->assertStringNotContainsString('Afebrile', (string) DB::table('ward_round_entries')->value('note'), 'Encrypted at rest.');
        $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/entries", ['admission_id' => $a1, 'note' => 'Again'])->assertStatus(409)->assertJsonPath('error.code', 'already_seen');
        $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/entries", ['admission_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'note' => 'Nobody'])->assertStatus(409)->assertJsonPath('error.code', 'not_on_ward');

        $open = $this->as($this->doctor)->getJson("/api/v1/ward-rounds/{$round}")->assertOk()->json('data');
        $this->assertSame('open', $open['status']);
        $this->assertCount(1, $open['not_seen']);
        $this->assertSame(['A1', $this->patient->mrn, $this->doctor->name], [$open['entries'][0]['bed'], $open['entries'][0]['patient']['mrn'], $open['entries'][0]['seen_by_name']]);
        $this->assertSame(['A2', null, 'Male Medical'], [$open['not_seen'][0]['bed'], $open['not_seen'][0]['last_entry'], $open['ward_name']]);
        $row = $this->as($this->doctor)->getJson("/api/v1/wards/{$this->wardA}/rounds")->assertOk()->json('data.0');
        $this->assertSame([2, 1, $this->doctor->name], [$row['patients_on_ward'], $row['patients_seen'], $row['started_by_name']]);

        $ended = $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/end", ['summary' => 'One patient not yet seen'])->assertOk()->json('data');
        $this->assertSame(2, $ended['patients_on_ward']);
        $this->assertSame(1, $ended['patients_seen']);
        $this->assertSame($a2, $ended['not_seen'][0]['admission_id']);
        $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/end")->assertStatus(409);
        $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/entries", ['admission_id' => $a2, 'note' => 'Too late'])->assertStatus(409);
        $this->assertTrue(AuditLog::query()->where('action', 'ward_round.ended')->where('entity_id', $round)->exists());

        $next = $this->as($this->doctor)->postJson("/api/v1/wards/{$this->wardA}/rounds")->assertCreated()->json('data');   // a new round can start after the last one ended
        $before = collect($next['not_seen'])->firstWhere('admission_id', $a1)['last_entry'];
        $this->assertSame(['Continue antibiotics', true], [$before['plan'], $before['needs_review']], 'The next round starts from what was planned.');
        $this->as($this->doctor)->getJson("/api/v1/admissions/{$a1}/round-entries")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.plan', 'Continue antibiotics');
        $this->as($this->admin)->getJson("/api/v1/admissions/{$a1}/round-entries")->assertForbidden();
        $this->as($this->doctor2)->getJson("/api/v1/admissions/{$a1}/round-entries")->assertNotFound();
        $this->assertCount(2, $this->as($this->doctor)->getJson("/api/v1/wards/{$this->wardA}/rounds")->json('data'));
    }

    public function test_a_discharged_patient_is_not_on_the_round(): void
    {
        $a1 = $this->admit($this->patient, $this->bedA1);
        $round = $this->as($this->doctor)->postJson("/api/v1/wards/{$this->wardA}/rounds")->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$a1}/discharge", ['type' => 'discharged'])->assertOk();
        $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/entries", ['admission_id' => $a1, 'note' => 'Gone home'])->assertStatus(409)->assertJsonPath('error.code', 'not_on_ward');
        $this->assertSame(0, $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/end")->json('data.patients_on_ward'));
    }

    public function test_the_database_allows_one_open_round_per_ward(): void
    {
        $this->as($this->doctor)->postJson("/api/v1/wards/{$this->wardA}/rounds")->assertCreated();
        $row = (array) DB::table('ward_rounds')->first();
        $row['id'] = (string) \Illuminate\Support\Str::ulid();
        $this->expectException(QueryException::class);
        DB::table('ward_rounds')->insert($row);
    }

    // ------------------------------------------------------------ medicines on the ward

    private function prescribe($patient, string $drug, ?string $encounter = null, array $more = []): array
    {
        $encounter ??= $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $patient->id, 'facility_id' => $this->f1->id, 'type' => 'inpatient'])->assertCreated()->json('data.id');

        return $this->as($this->doctor)->postJson("/api/v1/encounters/{$encounter}/prescriptions", ['items' => [$more + ['medication_name' => $drug, 'dose' => '1 g', 'route' => 'oral', 'frequency' => 'every 8 hours', 'duration_days' => 5]]])->assertCreated()->json('data');
    }

    public function test_the_ward_list_shows_each_patients_medicines_and_when_they_were_last_given(): void
    {
        Carbon::setTestNow('2027-03-01 08:00:00');
        $old = $this->prescribe($this->patient, 'Lisinopril', null, ['duration_days' => 30]);
        $ended = $this->prescribe($this->patient, 'Doxycycline', $old['encounter_id'], ['duration_days' => 2]);
        Carbon::setTestNow('2027-03-10 08:00:00');
        $this->as($this->doctor)->postJson("/api/v1/patients/{$this->patient->id}/allergies", ['allergen' => 'Penicillin', 'severity' => 'severe'])->assertCreated();
        $a1 = $this->admit($this->patient, $this->bedA1);
        $a2 = $this->admit($this->patient2, $this->bedA2);
        Carbon::setTestNow('2027-03-10 09:00:00');
        $rx = $this->prescribe($this->patient, 'Paracetamol', $old['encounter_id']);
        $stopped = $this->prescribe($this->patient, 'Ibuprofen', $old['encounter_id']);
        $this->as($this->doctor)->postJson("/api/v1/prescriptions/{$stopped['id']}/cancel", ['reason' => 'Bleeding risk'])->assertOk();
        $item = $rx['items'][0]['id'];
        $given = $this->as($this->nurse)->postJson("/api/v1/prescription-items/{$item}/administrations", ['status' => 'given', 'dose_given' => '10 g', 'entries_seen' => 0])->assertCreated()->json('data.id');
        $this->as($this->nurse)->postJson("/api/v1/medication-administrations/{$given}/correct", ['status' => 'given', 'dose_given' => '1 g', 'administered_at' => '2027-03-10T08:55:00Z', 'reason' => 'Typed one zero too many'])->assertCreated();
        Carbon::setTestNow('2027-03-10 17:00:00');
        $this->as($this->nurse2)->postJson("/api/v1/prescription-items/{$item}/administrations", ['status' => 'refused', 'reason' => 'Feels sick', 'entries_seen' => 2])->assertCreated();

        $rows = collect($this->as($this->nurse)->getJson("/api/v1/wards/{$this->wardA}/medicines")->assertOk()->json('data'))->keyBy('admission_id');
        $this->assertSame(['A1', $this->patient->mrn, 'Penicillin'], [$rows[$a1]['bed'], $rows[$a1]['patient']['mrn'], $rows[$a1]['allergies'][0]['allergen']]);
        $this->assertSame([], $rows[$a2]['medicines']);
        $this->assertSame([], $rows[$a2]['allergies']);
        $this->assertSame([['Paracetamol', 'current'], ['Ibuprofen', 'stopped']], array_map(fn ($m) => [$m['name'], $m['state']], $rows[$a1]['medicines']));
        $m = $rows[$a1]['medicines'][0];
        $this->assertSame([3, 'refused', 'Feels sick', $this->nurse2->name], [$m['entries_count'], $m['last']['status'], $m['last']['reason'], $m['last']['by']]);
        $this->assertSame(['given', '1 g', $this->nurse->name], [$m['last_given']['status'], $m['last_given']['dose_given'], $m['last_given']['by']], 'The wrong entry is not what was last given.');
        $this->assertStringStartsWith('2027-03-10T08:55:00', $m['last_given']['administered_at']);
        $this->assertSame('Bleeding risk', $rows[$a1]['medicines'][1]['stopped_because']);

        $chart = $this->as($this->doctor)->getJson("/api/v1/admissions/{$a1}/medicines")->assertOk()->json('data');
        $this->assertSame(['refused', 'given', 'given'], array_column($chart['entries'], 'status'));
        $this->assertSame([false, true, false], array_column($chart['entries'], 'superseded'), 'Newest first by the time it was given.');
        $this->assertSame(['Lisinopril'], array_column($chart['before'], 'name'), 'Still being taken when they came in; the course that had ended is not.');
        $this->assertSame([$this->doctor->name, 'issued'], [$chart['medicines'][0]['prescribed_by'], $chart['medicines'][0]['prescription_status']]);
        $this->assertTrue(AuditLog::query()->where('action', 'medicine_chart.viewed')->where('entity_id', $a1)->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'ward_medicines.viewed')->where('entity_id', $this->wardA)->exists());
    }

    public function test_the_medicine_chart_is_for_clinical_staff_of_this_hospital_site(): void
    {
        $a1 = $this->admit($this->patient, $this->bedA1);
        $nurseF2 = $this->member($this->org, 'Nurse', [$this->f2->id]);
        foreach (["/api/v1/wards/{$this->wardA}/medicines", "/api/v1/admissions/{$a1}/medicines"] as $url) {
            $this->as($this->admin)->getJson($url)->assertForbidden();
            $this->as($this->accountant)->getJson($url)->assertForbidden();
            $this->as($nurseF2)->getJson($url)->assertNotFound();
        }
        $this->as($nurseF2)->getJson("/api/v1/medication-administrations/witnesses?facility_id={$this->f1->id}")->assertNotFound();
    }

    public function test_medicines_from_another_site_or_after_the_stay_are_not_on_its_chart(): void
    {
        Carbon::setTestNow('2027-03-10 08:00:00');
        $a1 = $this->admit($this->patient, $this->bedA1);
        $elsewhere = $this->as($this->doctor2)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f2->id])->assertCreated()->json('data.id');
        $this->as($this->doctor2)->postJson("/api/v1/encounters/{$elsewhere}/prescriptions", ['items' => [['medication_name' => 'Metformin', 'dose' => '500 mg', 'route' => 'oral', 'frequency' => 'twice daily']]])->assertCreated();
        $this->prescribe($this->patient, 'Paracetamol');
        Carbon::setTestNow('2027-03-12 08:00:00');
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$a1}/discharge", ['type' => 'discharged'])->assertOk();
        Carbon::setTestNow('2027-03-20 08:00:00');
        $this->prescribe($this->patient, 'Vitamin C');

        $chart = $this->as($this->doctor)->getJson("/api/v1/admissions/{$a1}/medicines")->assertOk()->json('data');
        $this->assertSame(['Paracetamol'], array_column($chart['medicines'], 'name'));
        $this->assertSame([], $chart['before']);
        $this->assertSame('discharged', $chart['status']);
    }

    // ------------------------------------------------------------ prescribing for somebody in a bed

    public function test_a_doctor_prescribes_for_somebody_in_a_bed_after_their_visit_was_closed(): void
    {
        $visit = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->json('data.id');
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$visit}/complete", ['disposition' => 'admitted'])->assertOk();
        $stay = $this->as($this->nurse)->postJson('/api/v1/admissions', ['patient_id' => $this->patient->id, 'bed_id' => $this->bedA1, 'source' => 'direct', 'reason' => 'Severe malaria', 'encounter_id' => $visit])->json('data.id');
        $order = fn ($user, string $name, array $more = []) => $this->as($user)->postJson("/api/v1/admissions/{$stay}/prescriptions", ['items' => [['medication_name' => $name, 'dose' => '1 g', 'route' => 'oral', 'frequency' => 'every 8 hours', 'duration_days' => 5]]] + $more);

        $order($this->nurse, 'Paracetamol')->assertForbidden();
        $order($this->doctor2, 'Paracetamol')->assertNotFound();
        $this->as($this->doctor)->postJson("/api/v1/patients/{$this->patient->id}/allergies", ['allergen' => 'Penicillin', 'severity' => 'severe'])->assertCreated();
        $order($this->doctor, 'Penicillin V')->assertStatus(409)->assertJsonPath('error.code', 'allergy_conflict');
        $this->assertSame(1, DB::table('encounters')->count(), 'A prescription that was stopped by a check leaves no visit behind.');

        $first = $order($this->doctor, 'Paracetamol')->assertCreated()->json('data');
        $second = $order($this->member($this->org, 'Doctor', [$this->f1->id]), 'Artesunate')->assertCreated()->json('data');
        $this->assertSame($first['encounter_id'], $second['encounter_id'], 'Everything ordered during the stay is on one visit.');
        $this->assertNotSame($visit, $first['encounter_id']);
        $this->as($this->doctor)->getJson("/api/v1/encounters/{$first['encounter_id']}")->assertOk()->assertJsonPath('data.type', 'inpatient')->assertJsonPath('data.status', 'open')->assertJsonPath('data.chief_complaint', 'Severe malaria');
        $this->assertSame(['Paracetamol', 'Artesunate'], array_column($this->as($this->nurse)->getJson("/api/v1/admissions/{$stay}/medicines")->assertOk()->json('data.medicines'), 'name'));

        $this->as($this->nurse)->postJson("/api/v1/admissions/{$stay}/discharge", ['type' => 'lama'])->assertOk();
        $this->as($this->doctor)->getJson("/api/v1/encounters/{$first['encounter_id']}")->assertJsonPath('data.status', 'completed')->assertJsonPath('data.disposition', 'left_ama');
        $order($this->doctor, 'Vitamin C')->assertStatus(409)->assertJsonPath('error.code', 'not_admitted');
    }

    public function test_an_open_visit_of_the_stay_is_used_and_stays_the_doctors_to_close(): void
    {
        $visit = $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id, 'type' => 'inpatient'])->json('data.id');
        $stay = $this->as($this->nurse)->postJson('/api/v1/admissions', ['patient_id' => $this->patient->id, 'bed_id' => $this->bedA1, 'source' => 'direct', 'reason' => 'Observation', 'encounter_id' => $visit])->json('data.id');
        $rx = $this->as($this->doctor)->postJson("/api/v1/admissions/{$stay}/prescriptions", ['items' => [['medication_name' => 'Paracetamol', 'dose' => '1 g', 'route' => 'oral', 'frequency' => 'daily']]])->assertCreated()->json('data');
        $this->assertSame($visit, $rx['encounter_id']);
        $this->as($this->nurse)->postJson("/api/v1/admissions/{$stay}/discharge", ['type' => 'discharged'])->assertOk();
        $this->as($this->doctor)->getJson("/api/v1/encounters/{$visit}")->assertJsonPath('data.status', 'open');
    }

    public function test_a_stopped_medicine_is_shown_as_stopped_on_the_chart(): void
    {
        Carbon::setTestNow('2027-03-01 08:00:00');
        $home = $this->prescribe($this->patient, 'Lisinopril', null, ['duration_days' => 30]);
        Carbon::setTestNow('2027-03-10 08:00:00');
        $stay = $this->admit($this->patient, $this->bedA1);
        $rx = $this->prescribe($this->patient, 'Paracetamol', $home['encounter_id']);
        $before = $this->as($this->doctor)->getJson("/api/v1/admissions/{$stay}/medicines")->json('data.before');
        $this->assertSame([$home['items'][0]['id']], array_column($before, 'id'));
        foreach ([$rx['items'][0]['id'], $before[0]['id']] as $item) {
            $this->as($this->doctor)->postJson("/api/v1/prescription-items/{$item}/stop", ['reason' => 'Liver values are too high'])->assertOk();
        }

        $chart = $this->as($this->nurse)->getJson("/api/v1/admissions/{$stay}/medicines")->assertOk()->json('data');
        $this->assertSame(['stopped', 'Liver values are too high', $this->doctor->name], [$chart['medicines'][0]['state'], $chart['medicines'][0]['stopped_because'], $chart['medicines'][0]['stopped_by']]);
        $this->assertStringStartsWith('2027-03-10T08:00:00', $chart['medicines'][0]['stopped_at']);
        $this->assertSame([], $chart['before']);
    }

    // ------------------------------------------------------------ ward handover

    public function test_a_ward_handover_covers_every_patient_and_flags_omissions(): void
    {
        $a1 = $this->admit($this->patient, $this->bedA1);
        $a2 = $this->admit($this->patient2, $this->bedA2);

        $draft = $this->as($this->nurse)->getJson("/api/v1/wards/{$this->wardA}/handover-draft")->assertOk()->json('data');
        $this->assertCount(2, $draft['patients']);
        $this->as($this->admin)->getJson("/api/v1/wards/{$this->wardA}/handover-draft")->assertForbidden();

        $body = ['shift' => 'night', 'summary' => 'Short staffed, one oxygen cylinder low', 'items' => [
            ['admission_id' => $a1, 'situation' => 'Spiking temperature at 02:00', 'assessment' => 'Possible sepsis', 'recommendation' => 'Review at 06:00', 'risk' => 'high']]];
        $this->as($this->nurse)->postJson("/api/v1/wards/{$this->wardA}/handovers", ['shift' => 'dawn'] + $body)->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/wards/{$this->wardA}/handovers", array_merge($body, ['items' => [['admission_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'situation' => 'Nobody']]]))->assertStatus(409)->assertJsonPath('error.code', 'not_on_ward');

        $res = $this->as($this->nurse)->postJson("/api/v1/wards/{$this->wardA}/handovers", $body)->assertCreated()->json('data');
        $this->assertSame(2, $res['patients_on_ward']);
        $this->assertSame('high', $res['items'][0]['risk']);
        $this->assertCount(1, $res['patients_without_item'], 'The patient left out is flagged.');
        $this->assertStringNotContainsString('sepsis', (string) DB::table('ward_handover_items')->value('assessment'), 'Encrypted at rest.');
        $this->assertSame($this->patient2->mrn, $res['patients_without_item'][0]['mrn']);

        $this->assertSame(['A1', 'A2', true, $this->nurse->name], [$res['items'][0]['bed'], $res['patients_without_item'][0]['bed'], $res['is_yours'], $res['handed_over_by_name']]);

        // a second one written at the same time, or a retry of one that did arrive, is refused until its writer has seen the first
        $this->assertNull($draft['last_handover_id']);
        $this->as($this->nurse2)->postJson("/api/v1/wards/{$this->wardA}/handovers", $body + ['last_handover_id' => null])->assertStatus(409)->assertJsonPath('error.code', 'handover_exists');
        $again = $this->as($this->nurse2)->getJson("/api/v1/wards/{$this->wardA}/handover-draft")->json('data');
        $this->assertSame($res['id'], $again['last_handover_id']);
        $this->assertSame(['Possible sepsis', 'high'], [collect($again['patients'])->firstWhere('admission_id', $a1)['last_item']['assessment'], collect($again['patients'])->firstWhere('admission_id', $a1)['last_item']['risk']]);
        $this->assertNull(collect($again['patients'])->firstWhere('admission_id', $a2)['last_item']);

        // the author cannot acknowledge their own handover; a colleague can, once
        $this->as($this->nurse)->postJson("/api/v1/ward-handovers/{$res['id']}/acknowledge")->assertForbidden();
        $this->as($this->nurse2)->postJson("/api/v1/ward-handovers/{$res['id']}/acknowledge")->assertOk()->assertJsonPath('data.acknowledged_by', $this->nurse2->id);
        $this->as($this->nurse2)->postJson("/api/v1/ward-handovers/{$res['id']}/acknowledge")->assertStatus(409);
        $list = $this->as($this->nurse2)->getJson("/api/v1/wards/{$this->wardA}/handovers")->json('data');
        $this->assertCount(1, $list);
        $this->assertSame([1, 1, false, $this->nurse2->name], [$list[0]['patients_covered'], $list[0]['high_risk'], $list[0]['is_yours'], $list[0]['acknowledged_by_name']]);
        $this->assertTrue(AuditLog::query()->where('action', 'ward_handover.acknowledged')->exists());
    }

    public function test_handover_text_is_clinical_and_wards_are_facility_scoped(): void
    {
        $a1 = $this->admit($this->patient, $this->bedA1);
        $id = $this->as($this->nurse)->postJson("/api/v1/wards/{$this->wardA}/handovers", ['shift' => 'morning', 'items' => [['admission_id' => $a1, 'situation' => 'Stable overnight']]])->assertCreated()->json('data.id');

        $nurseF2 = $this->member($this->org, 'Nurse', [$this->f2->id]);
        $this->as($nurseF2)->getJson("/api/v1/ward-handovers/{$id}")->assertNotFound();
        $this->as($nurseF2)->getJson("/api/v1/wards/{$this->wardA}/handovers")->assertNotFound();
        $this->as($this->nurse)->getJson("/api/v1/ward-handovers/{$id}")->assertOk()->assertJsonPath('data.items.0.situation', 'Stable overnight');
    }
}
