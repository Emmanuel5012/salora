<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Fluid balance charts, nursing assessments, and the HR additions: holidays, leave balances, training, appraisals. */
class NursingAndHrExtrasTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $nurse;

    private $nurseF2;

    private $doctor;

    private $hr;

    private $hrF2;

    private $staff;

    private $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Care Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->nurseF2 = $this->member($this->org, 'Nurse', [$this->f2->id]);
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->hr = $this->member($this->org, 'Human Resources Officer', [$this->f1->id]);
        $this->hrF2 = $this->member($this->org, 'Human Resources Officer', [$this->f2->id]);
        $this->staff = $this->member($this->org, 'Receptionist', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function mid($u): string
    {
        return $this->membershipId($this->org, $u);
    }

    private function encounter(): string
    {
        return $this->as($this->doctor)->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->assertCreated()->json('data.id');
    }

    // ------------------------------------------------------------ fluid balance

    public function test_intake_and_output_are_charted_and_totalled(): void
    {
        $enc = $this->encounter();
        $add = fn (array $b) => $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/fluid-entries", $b);
        $add(['direction' => 'intake', 'kind' => 'oral', 'volume_ml' => 500])->assertCreated();
        $add(['direction' => 'intake', 'kind' => 'iv', 'volume_ml' => 1000, 'note' => 'Normal saline'])->assertCreated();
        $add(['direction' => 'output', 'kind' => 'urine', 'volume_ml' => 700])->assertCreated();
        $wrong = $add(['direction' => 'output', 'kind' => 'drain', 'volume_ml' => 300])->json('data.id');

        $add(['direction' => 'intake', 'kind' => 'urine', 'volume_ml' => 10])->assertStatus(422)->assertJsonPath('error.code', 'invalid_kind');
        $add(['direction' => 'output', 'kind' => 'iv', 'volume_ml' => 10])->assertStatus(422);
        $add(['direction' => 'intake', 'kind' => 'oral', 'volume_ml' => 0])->assertStatus(422);
        $add(['direction' => 'intake', 'kind' => 'oral', 'volume_ml' => 6000])->assertStatus(422);
        $add(['direction' => 'intake', 'kind' => 'oral', 'volume_ml' => 100, 'recorded_at' => now()->subHours(30)->toIso8601String()])->assertStatus(422)->assertJsonPath('error.code', 'bad_time');
        $add(['direction' => 'intake', 'kind' => 'oral', 'volume_ml' => 100, 'recorded_at' => now()->addHour()->toIso8601String()])->assertStatus(422);

        $b = $this->as($this->nurse)->getJson("/api/v1/encounters/{$enc}/fluid-balance")->assertOk()->json('data');
        $this->assertSame(1500, $b['intake_ml']);
        $this->assertSame(1000, $b['output_ml']);
        $this->assertSame(500, $b['net_ml']);
        $this->assertSame(['oral' => 500, 'iv' => 1000], $b['intake_by_kind']);

        // a wrong entry drops out of the totals but is kept
        $this->as($this->nurse)->postJson("/api/v1/fluid-entries/{$wrong}/entered-in-error", ['reason' => 'x'])->assertStatus(422);
        $this->as($this->nurse)->postJson("/api/v1/fluid-entries/{$wrong}/entered-in-error", ['reason' => 'Measured the wrong drain'])->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/fluid-entries/{$wrong}/entered-in-error", ['reason' => 'Measured the wrong drain'])->assertStatus(409);
        $after = $this->as($this->nurse)->getJson("/api/v1/encounters/{$enc}/fluid-balance")->json('data');
        $this->assertSame(700, $after['output_ml']);
        $this->assertSame(4, DB::table('fluid_entries')->count());

        // old entries fall outside a short window
        DB::table('fluid_entries')->where('kind', 'oral')->update(['recorded_at' => now()->subHours(10)]);
        $this->assertSame(1000, $this->as($this->nurse)->getJson("/api/v1/encounters/{$enc}/fluid-balance?hours=6")->json('data.intake_ml'));
        $this->as($this->nurse)->getJson("/api/v1/encounters/{$enc}/fluid-balance?hours=500")->assertStatus(422);
    }

    public function test_fluid_charting_needs_nursing_an_open_encounter_and_the_right_facility(): void
    {
        $enc = $this->encounter();
        $body = ['direction' => 'intake', 'kind' => 'oral', 'volume_ml' => 200];
        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/fluid-entries", $body)->assertForbidden();
        $this->as($this->nurseF2)->postJson("/api/v1/encounters/{$enc}/fluid-entries", $body)->assertNotFound();
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/fluid-entries", $body)->assertCreated();
        $this->assertSame(200, $this->as($this->nurse)->getJson("/api/v1/patients/{$this->patient->id}/fluid-balance")->json('data.intake_ml'));
        $this->assertSame(0, $this->as($this->nurseF2)->getJson("/api/v1/patients/{$this->patient->id}/fluid-balance")->json('data.intake_ml'), 'Another facility sees none of it.');

        $this->as($this->doctor)->postJson("/api/v1/encounters/{$enc}/complete", ['disposition' => 'discharged'])->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/encounters/{$enc}/fluid-entries", $body)->assertStatus(409)->assertJsonPath('error.code', 'encounter_closed');
    }

    // ------------------------------------------------------------ assessments

    private function assess(string $enc, string $tool, array $items, $user = null)
    {
        return $this->as($user ?? $this->nurse)->postJson("/api/v1/encounters/{$enc}/nursing-assessments", ['tool' => $tool, 'items' => $items, 'note' => 'Reviewed at the bedside']);
    }

    public function test_the_standard_tools_are_scored_from_the_answers(): void
    {
        $enc = $this->encounter();
        $braden = $this->assess($enc, 'braden', ['sensory_perception' => 1, 'moisture' => 1, 'activity' => 1, 'mobility' => 1, 'nutrition' => 1, 'friction_shear' => 1])->assertCreated();
        $this->assertSame(6, $braden->json('data.score'));
        $this->assertSame('very high risk', $braden->json('data.band'));
        $this->assertSame('no risk', $this->assess($enc, 'braden', ['sensory_perception' => 4, 'moisture' => 4, 'activity' => 4, 'mobility' => 4, 'nutrition' => 4, 'friction_shear' => 3])->json('data.band'));

        $morse = $this->assess($enc, 'morse', ['history_of_falling' => 25, 'secondary_diagnosis' => 15, 'ambulatory_aid' => 30, 'iv_therapy' => 20, 'gait' => 20, 'mental_status' => 15])->json('data');
        $this->assertSame(125, $morse['score']);
        $this->assertSame('high risk', $morse['band']);
        $this->assertSame('no risk', $this->assess($enc, 'morse', ['history_of_falling' => 0, 'secondary_diagnosis' => 0, 'ambulatory_aid' => 0, 'iv_therapy' => 0, 'gait' => 0, 'mental_status' => 0])->json('data.band'));

        $gcs = $this->assess($enc, 'gcs', ['eye' => 2, 'verbal' => 2, 'motor' => 4])->json('data');
        $this->assertSame(8, $gcs['score']);
        $this->assertSame('severe', $gcs['band']);
        $this->assertSame('mild', $this->assess($enc, 'gcs', ['eye' => 4, 'verbal' => 5, 'motor' => 6])->json('data.band'));
        $pain = $this->assess($enc, 'pain', ['rating' => 7])->json('data');
        $this->assertSame([7, 'severe'], [$pain['score'], $pain['band']]);
        $this->assertStringNotContainsString('bedside', (string) DB::table('nursing_assessments')->value('note'), 'The note is encrypted at rest.');
    }

    public function test_answers_must_be_complete_and_within_the_tool(): void
    {
        $enc = $this->encounter();
        $ok = ['eye' => 4, 'verbal' => 5, 'motor' => 6];
        $this->assess($enc, 'gcs', ['eye' => 4, 'verbal' => 5])->assertStatus(422)->assertJsonPath('error.code', 'invalid_item');
        $this->assess($enc, 'gcs', ['eye' => 5, 'verbal' => 5, 'motor' => 6])->assertStatus(422)->assertJsonPath('error.details.item', 'eye');
        $this->assess($enc, 'gcs', ['eye' => 'a', 'verbal' => 5, 'motor' => 6])->assertStatus(422);
        $this->assess($enc, 'gcs', $ok + ['extra' => 1])->assertStatus(422)->assertJsonPath('error.code', 'unknown_item');
        $this->assess($enc, 'braden', ['sensory_perception' => 1, 'moisture' => 1, 'activity' => 1, 'mobility' => 1, 'nutrition' => 1, 'friction_shear' => 4])->assertStatus(422);
        $this->assess($enc, 'morse', ['history_of_falling' => 10, 'secondary_diagnosis' => 0, 'ambulatory_aid' => 0, 'iv_therapy' => 0, 'gait' => 0, 'mental_status' => 0])->assertStatus(422);
        $this->assess($enc, 'apgar', [])->assertStatus(422);
        $this->assess($enc, 'gcs', $ok, $this->doctor)->assertForbidden();
        $this->assertSame(0, DB::table('nursing_assessments')->count());
    }

    public function test_a_trend_lists_one_tool_and_leaves_out_mistakes(): void
    {
        $enc = $this->encounter();
        $a = $this->assess($enc, 'pain', ['rating' => 8])->json('data.id');
        $this->assess($enc, 'pain', ['rating' => 5])->assertCreated();
        $this->assess($enc, 'gcs', ['eye' => 4, 'verbal' => 5, 'motor' => 6])->assertCreated();
        $this->as($this->nurse)->postJson("/api/v1/nursing-assessments/{$a}/entered-in-error", ['reason' => 'Wrong patient'])->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/nursing-assessments/{$a}/entered-in-error", ['reason' => 'Wrong patient'])->assertStatus(409);

        $pain = $this->as($this->nurse)->getJson("/api/v1/patients/{$this->patient->id}/nursing-assessments?tool=pain")->assertOk()->json('data');
        $this->assertSame([5], array_column($pain, 'score'));
        $this->assertCount(2, $this->as($this->nurse)->getJson("/api/v1/patients/{$this->patient->id}/nursing-assessments")->json('data'));
        $this->assertSame([], $this->as($this->nurseF2)->getJson("/api/v1/patients/{$this->patient->id}/nursing-assessments")->json('data'));
    }

    // ------------------------------------------------------------ public holidays and leave balances

    public function test_leave_is_counted_in_working_days_and_capped_by_the_allowance(): void
    {
        $hr = $this->hr;
        $this->as($hr)->postJson('/api/v1/hr/public-holidays', ['holiday_date' => '2027-03-03', 'name' => 'Founders day'])->assertCreated();
        $this->as($hr)->postJson('/api/v1/hr/public-holidays', ['holiday_date' => '2027-03-03', 'name' => 'Again'])->assertStatus(409);
        $this->as($this->staff)->postJson('/api/v1/hr/public-holidays', ['holiday_date' => '2027-04-01', 'name' => 'X'])->assertForbidden();
        $this->assertCount(1, $this->as($this->staff)->getJson('/api/v1/hr/public-holidays?year=2027')->json('data'));

        $m = $this->mid($this->staff);
        $this->as($hr)->putJson("/api/v1/hr/staff/{$m}/leave-entitlements", ['year' => 2027, 'allowances' => ['annual' => 5]])->assertOk()->assertJsonPath('data.annual.remaining', 5);
        $this->as($hr)->putJson("/api/v1/hr/staff/{$m}/leave-entitlements", ['year' => 2027, 'allowances' => ['holiday' => 5]])->assertStatus(422);

        // Mon 1 to Fri 5 March 2027 is five weekdays, one of them a holiday: four working days
        $first = $this->as($this->staff)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-05'])->assertCreated()->json('data.id');
        $bal = $this->as($this->staff)->getJson('/api/v1/my/leave/balance?year=2027')->assertOk()->json('data.balances.annual');
        $this->assertEquals(4, $bal['pending']);
        $this->assertEquals(1, $bal['remaining']);

        $this->as($this->staff)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => '2027-03-08', 'ends_on' => '2027-03-09'])->assertStatus(409)->assertJsonPath('error.code', 'insufficient_balance')->assertJsonPath('error.details.requested', 2);
        $this->as($this->staff)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => '2027-03-06', 'ends_on' => '2027-03-07'])->assertCreated();   // a weekend uses no days
        $this->as($this->staff)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => '2027-03-07', 'ends_on' => '2027-03-08'])->assertStatus(409)->assertJsonPath('error.code', 'leave_overlap');
        $this->as($this->staff)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-10'])->assertCreated();
        $this->as($this->staff)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => '2027-03-11', 'ends_on' => '2027-03-11'])->assertStatus(409);
        $this->as($this->staff)->postJson('/api/v1/my/leave', ['type' => 'sick', 'starts_on' => '2027-03-11', 'ends_on' => '2027-03-12'])->assertCreated();   // sick leave has no cap set

        // cancelling frees days; the HR officer sees the same balance
        $this->as($this->staff)->postJson("/api/v1/my/leave/{$first}/cancel")->assertOk();
        $this->assertEquals(4, $this->as($hr)->getJson("/api/v1/hr/staff/{$m}/leave-balance?year=2027")->json('data.balances.annual.remaining'));
        $this->as($this->staff)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => '2027-03-15', 'ends_on' => '2027-03-15'])->assertCreated();
        $this->as($this->hrF2)->getJson("/api/v1/hr/staff/{$m}/leave-balance")->assertNotFound();
    }

    public function test_leave_over_new_year_is_counted_in_each_year(): void
    {
        $m = $this->mid($this->staff);
        $this->as($this->hr)->putJson("/api/v1/hr/staff/{$m}/leave-entitlements", ['year' => 2027, 'allowances' => ['annual' => 1]])->assertOk();
        $this->as($this->hr)->putJson("/api/v1/hr/staff/{$m}/leave-entitlements", ['year' => 2028, 'allowances' => ['annual' => 10]])->assertOk();
        // Thu 30 Dec 2027 to Tue 4 Jan 2028: 2 working days in 2027 (Thu, Fri), 2 in 2028 (Mon, Tue)
        $this->as($this->staff)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => '2027-12-30', 'ends_on' => '2028-01-04'])->assertStatus(409)->assertJsonPath('error.details.year', 2027);
        $this->as($this->hr)->putJson("/api/v1/hr/staff/{$m}/leave-entitlements", ['year' => 2027, 'allowances' => ['annual' => 2]])->assertOk();
        $this->as($this->staff)->postJson('/api/v1/my/leave', ['type' => 'annual', 'starts_on' => '2027-12-30', 'ends_on' => '2028-01-04'])->assertCreated();
        $this->assertEquals(0, $this->as($this->staff)->getJson('/api/v1/my/leave/balance?year=2027')->json('data.balances.annual.remaining'));
        $this->assertEquals(8, $this->as($this->staff)->getJson('/api/v1/my/leave/balance?year=2028')->json('data.balances.annual.remaining'));
    }

    // ------------------------------------------------------------ training

    public function test_training_is_recorded_with_expiry_and_gaps_are_reported(): void
    {
        $fire = $this->as($this->hr)->postJson('/api/v1/hr/training-courses', ['name' => 'Fire safety', 'validity_months' => 12, 'mandatory' => true])->assertCreated()->json('data.id');
        $bls = $this->as($this->hr)->postJson('/api/v1/hr/training-courses', ['name' => 'Basic life support', 'validity_months' => 24, 'mandatory' => true])->json('data.id');
        $this->as($this->hr)->postJson('/api/v1/hr/training-courses', ['name' => 'Fire safety'])->assertStatus(422);
        $this->as($this->staff)->postJson('/api/v1/hr/training-courses', ['name' => 'X'])->assertForbidden();

        $m = $this->mid($this->staff);
        $gaps = $this->as($this->hr)->getJson('/api/v1/hr/training/compliance')->json('data');
        $this->assertSame(2, $gaps['mandatory_courses']);
        $this->assertContains(['staff' => $m, 'course' => 'Fire safety', 'status' => 'missing'], array_map(fn ($g) => ['staff' => $g['membership_id'], 'course' => $g['course'], 'status' => $g['status']], $gaps['gaps']));

        $rec = $this->as($this->hr)->postJson("/api/v1/hr/staff/{$m}/training", ['course_id' => $fire, 'completed_on' => now()->subMonths(2)->toDateString(), 'certificate_ref' => 'FS-1'])->assertCreated()->json('data');
        $this->assertSame(now()->subMonths(2)->addMonthsNoOverflow(12)->toDateString(), $rec['expires_on']);
        $this->as($this->hr)->postJson("/api/v1/hr/staff/{$m}/training", ['course_id' => $bls, 'completed_on' => now()->subMonths(23)->toDateString()])->assertCreated();
        $this->as($this->hr)->postJson("/api/v1/hr/staff/{$m}/training", ['course_id' => $bls, 'completed_on' => now()->addDay()->toDateString()])->assertStatus(422);

        $statuses = collect($this->as($this->hr)->getJson('/api/v1/hr/training/compliance?within_days=60')->json('data.gaps'))->where('membership_id', $m)->pluck('status', 'course')->all();
        $this->assertSame(['Basic life support' => 'expiring'], $statuses, 'BLS runs out in about a month; fire safety is current.');

        DB::table('training_records')->where('course_id', $fire)->update(['completed_on' => now()->subMonths(14)->toDateString(), 'expires_on' => now()->subMonths(2)->toDateString()]);
        $statuses = collect($this->as($this->hr)->getJson('/api/v1/hr/training/compliance?within_days=0')->json('data.gaps'))->where('membership_id', $m)->pluck('status', 'course')->all();
        $this->assertSame(['Fire safety' => 'expired'], $statuses);
        $this->assertCount(2, $this->as($this->hr)->getJson("/api/v1/hr/staff/{$m}/training")->json('data'));
        $this->assertEqualsCanonicalizing(['Fire safety' => 'expired', 'Basic life support' => 'expiring'], array_column($this->as($this->staff)->getJson('/api/v1/my/training')->json('data'), 'status', 'course'));
        $this->as($this->hrF2)->postJson("/api/v1/hr/staff/{$m}/training", ['course_id' => $fire, 'completed_on' => now()->toDateString()])->assertNotFound();
        $this->as($this->hrF2)->getJson('/api/v1/hr/training/compliance')->assertOk();
        $this->assertNotContains($m, array_column($this->as($this->hrF2)->getJson('/api/v1/hr/training/compliance')->json('data.gaps'), 'membership_id'), 'Another facility\'s HR does not see this person.');
    }

    // ------------------------------------------------------------ appraisals

    public function test_an_appraisal_is_drafted_submitted_and_acknowledged_by_the_person(): void
    {
        $m = $this->mid($this->staff);
        $this->as($this->hr)->postJson('/api/v1/hr/staff/'.$this->mid($this->hr).'/appraisals', ['period_start' => '2026-01-01', 'period_end' => '2026-12-31'])->assertForbidden();
        $a = $this->as($this->hr)->postJson("/api/v1/hr/staff/{$m}/appraisals", ['period_start' => '2026-01-01', 'period_end' => '2026-12-31'])->assertCreated()->json('data.id');
        $this->as($this->hr)->postJson("/api/v1/hr/staff/{$m}/appraisals", ['period_start' => '2026-01-01', 'period_end' => '2026-12-31'])->assertStatus(409)->assertJsonPath('error.code', 'appraisal_exists');

        $this->as($this->hr)->postJson("/api/v1/hr/appraisals/{$a}/submit")->assertStatus(422);
        $this->as($this->hr)->patchJson("/api/v1/hr/appraisals/{$a}", ['ratings' => ['punctuality' => 6]])->assertStatus(422);
        $up = $this->as($this->hr)->patchJson("/api/v1/hr/appraisals/{$a}", ['ratings' => ['punctuality' => 4, 'teamwork' => 5, 'communication' => 3], 'strengths' => 'Reliable with patients', 'goals' => 'Complete the triage course'])->assertOk()->json('data');
        $this->assertEquals(4.0, $up['overall']);
        $this->assertStringNotContainsString('Reliable', (string) DB::table('appraisals')->value('strengths'), 'Encrypted at rest.');

        $this->assertSame([], $this->as($this->staff)->getJson('/api/v1/my/appraisals')->json('data'), 'A draft is not shown to the person.');
        $this->as($this->hr)->postJson("/api/v1/hr/appraisals/{$a}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->as($this->hr)->patchJson("/api/v1/hr/appraisals/{$a}", ['goals' => 'Changed'])->assertStatus(409);
        $mine = $this->as($this->staff)->getJson('/api/v1/my/appraisals')->json('data');
        $this->assertCount(1, $mine);
        $this->assertSame('Reliable with patients', $mine[0]['strengths']);

        $this->as($this->nurse)->postJson("/api/v1/my/appraisals/{$a}/acknowledge", [])->assertNotFound();   // someone else's
        $this->as($this->staff)->postJson("/api/v1/my/appraisals/{$a}/acknowledge", ['comment' => 'Thank you, I agree with the goals.'])->assertOk()->assertJsonPath('data.status', 'acknowledged');
        $this->as($this->staff)->postJson("/api/v1/my/appraisals/{$a}/acknowledge", [])->assertStatus(409);
        $this->assertCount(1, $this->as($this->hr)->getJson("/api/v1/hr/appraisals?membership_id={$m}&status=acknowledged")->json('data'));
        $this->assertSame([], $this->as($this->hrF2)->getJson("/api/v1/hr/appraisals?membership_id={$m}")->json('data'));
        $this->as($this->hrF2)->patchJson("/api/v1/hr/appraisals/{$a}", ['goals' => 'x'])->assertNotFound();
        $this->as($this->nurse)->getJson('/api/v1/hr/appraisals')->assertForbidden();
    }
}
