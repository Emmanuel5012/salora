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

        $ended = $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/end", ['summary' => 'One patient not yet seen'])->assertOk()->json('data');
        $this->assertSame(2, $ended['patients_on_ward']);
        $this->assertSame(1, $ended['patients_seen']);
        $this->assertSame($a2, $ended['not_seen'][0]['admission_id']);
        $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/end")->assertStatus(409);
        $this->as($this->doctor)->postJson("/api/v1/ward-rounds/{$round}/entries", ['admission_id' => $a2, 'note' => 'Too late'])->assertStatus(409);
        $this->assertTrue(AuditLog::query()->where('action', 'ward_round.ended')->where('entity_id', $round)->exists());

        $this->as($this->doctor)->postJson("/api/v1/wards/{$this->wardA}/rounds")->assertCreated();   // a new round can start after the last one ended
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

        // the author cannot acknowledge their own handover; a colleague can, once
        $this->as($this->nurse)->postJson("/api/v1/ward-handovers/{$res['id']}/acknowledge")->assertForbidden();
        $this->as($this->nurse2)->postJson("/api/v1/ward-handovers/{$res['id']}/acknowledge")->assertOk()->assertJsonPath('data.acknowledged_by', $this->nurse2->id);
        $this->as($this->nurse2)->postJson("/api/v1/ward-handovers/{$res['id']}/acknowledge")->assertStatus(409);
        $this->assertCount(1, $this->as($this->nurse2)->getJson("/api/v1/wards/{$this->wardA}/handovers")->json('data'));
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
