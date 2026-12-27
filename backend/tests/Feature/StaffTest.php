<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Staff and HR as the screens use them. The rules of shifts, leave and clocking are in OperationsTest, those of training and appraisals in NursingAndHrExtrasTest. */
class StaffTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $hr;

    private $nurse;

    private $doctor;

    private $away;

    protected function setUp(): void
    {
        parent::setUp();
        // Ten in the morning in Lagos, on a Wednesday.
        $this->travelTo('2027-03-03 09:00:00');
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Staff Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->hr = $this->member($this->org, 'Human Resources Officer', [$this->f1->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->doctor = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->away = $this->member($this->org, 'Doctor', [$this->f2->id]);
        $this->nurse->update(['name' => 'Ngozi Nurse']);
        $this->doctor->update(['name' => 'Ada Doctor']);
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function mid($user): string
    {
        return $this->membershipId($this->org, $user);
    }

    private function shift($user, string $from, string $to, string $kind = 'day'): string
    {
        return $this->as($this->hr)->postJson('/api/v1/hr/shifts', ['facility_id' => $this->f1->id, 'membership_id' => $this->mid($user), 'kind' => $kind, 'starts_at' => $from, 'ends_at' => $to])->assertCreated()->json('data.id');
    }

    private function leave($user, string $from, string $to, string $type = 'annual', ?string $decision = null): string
    {
        $id = $this->as($user)->postJson('/api/v1/my/leave', ['type' => $type, 'starts_on' => $from, 'ends_on' => $to, 'reason' => 'Family'])->assertCreated()->json('data.id');
        $decision && $this->as($this->hr)->postJson("/api/v1/hr/leave-requests/{$id}/decision", ['decision' => $decision, 'note' => 'Enough people that week'])->assertOk();

        return $id;
    }

    private function told($user): array
    {
        return DB::table('user_notifications')->where('user_id', $user->id)->orderBy('id')->get()->map(fn ($n) => [$n->kind, $n->title, $n->body])->all();
    }

    public function test_the_list_has_everybody_who_works_here_with_or_without_a_job_title(): void
    {
        $this->as($this->hr)->putJson('/api/v1/hr/staff/'.$this->mid($this->doctor).'/profile', ['job_title' => 'Consultant', 'employment_type' => 'permanent', 'licence_body' => 'MDCN', 'licence_number' => 'MDCN-77', 'licence_expires_on' => '2027-04-01'])->assertCreated();
        $list = collect($this->as($this->hr)->getJson('/api/v1/hr/staff')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame(['Ada Doctor', $this->hr->name, 'Ngozi Nurse'], $list->keys()->all());
        $this->assertSame(['Consultant', true, true, false, ['Doctor']], [$list['Ada Doctor']['job_title'], $list['Ada Doctor']['has_profile'], $list['Ada Doctor']['licence_ends_soon'], $list['Ada Doctor']['licence_expired'], $list['Ada Doctor']['roles']]);
        $this->assertSame([null, false], [$list['Ngozi Nurse']['job_title'], $list['Ngozi Nurse']['has_profile']]);
        $this->assertStringNotContainsString('MDCN-77', json_encode($list), 'The number is on the page of one person only.');

        $one = $this->as($this->hr)->getJson('/api/v1/hr/staff/'.$this->mid($this->doctor))->assertOk()->json('data');
        $this->assertSame(['MDCN-77', 'Facility F1', false], [$one['licence_number'], $one['facilities'][0]['name'], $one['is_you']]);
        $this->as($this->hr)->getJson('/api/v1/hr/staff/'.$this->mid($this->away))->assertNotFound();
        $this->as($this->nurse)->getJson('/api/v1/hr/staff')->assertForbidden();
        $this->as($this->nurse)->getJson('/api/v1/hr/staff/'.$this->mid($this->doctor))->assertForbidden();
    }

    public function test_the_same_shift_is_planned_on_several_days_and_the_impossible_ones_come_back(): void
    {
        $this->shift($this->nurse, '2027-03-09T06:00:00Z', '2027-03-09T14:00:00Z');
        $this->leave($this->nurse, '2027-03-11', '2027-03-11', 'annual', 'approve');
        DB::table('user_notifications')->delete();
        $times = array_map(fn ($d) => ['starts_at' => "2027-03-{$d}T07:00:00Z", 'ends_at' => "2027-03-{$d}T15:00:00Z"], ['08', '09', '10', '11']);
        $body = ['facility_id' => $this->f1->id, 'membership_id' => $this->mid($this->nurse), 'kind' => 'day', 'times' => $times];
        $done = $this->as($this->hr)->postJson('/api/v1/hr/shifts/plan', $body)->assertCreated()->json('data');
        $this->assertSame([2, [['2027-03-09T07:00:00Z', 'shift_overlap'], ['2027-03-11T07:00:00Z', 'on_leave']]], [$done['planned'], array_map(fn ($r) => [$r['starts_at'], $r['code']], $done['refused'])]);
        $this->assertSame([['shift', 'You have 2 new shifts', 'The first: Monday 8 March, 08:00 to 16:00, Facility F1.']], $this->told($this->nurse), 'Told once, in the time of the place.');

        $this->as($this->hr)->postJson('/api/v1/hr/shifts/plan', $body)->assertOk()->assertJsonPath('data.planned', 0);
        $this->as($this->hr)->postJson('/api/v1/hr/shifts/plan', ['membership_id' => $this->mid($this->away)] + $body)->assertNotFound();
        $this->as($this->nurse)->postJson('/api/v1/hr/shifts/plan', $body)->assertForbidden();
        $this->as($this->hr)->postJson('/api/v1/hr/shifts/plan', ['times' => [['starts_at' => '2027-03-20T07:00:00Z', 'ends_at' => '2027-03-20T06:00:00Z']]] + $body)->assertStatus(422);
    }

    public function test_the_roster_names_people_and_marks_a_shift_of_somebody_who_went_on_leave(): void
    {
        $id = $this->shift($this->nurse, '2027-03-05T18:00:00Z', '2027-03-06T06:00:00Z', 'night');
        $this->shift($this->doctor, '2027-03-05T07:00:00Z', '2027-03-05T15:00:00Z');
        $this->leave($this->nurse, '2027-03-06', '2027-03-08', 'annual', 'approve');
        $list = $this->as($this->hr)->getJson('/api/v1/hr/shifts?from=2027-03-05&to=2027-03-07')->assertOk()->json('data');
        $this->assertSame([['Ada Doctor', 'Facility F1', false], ['Ngozi Nurse', 'Facility F1', true]], array_map(fn ($s) => [$s['name'], $s['facility_name'], $s['on_leave']], $list));

        DB::table('user_notifications')->delete();
        $this->as($this->hr)->postJson("/api/v1/hr/shifts/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->as($this->hr)->postJson("/api/v1/hr/shifts/{$id}/cancel")->assertStatus(409);
        $this->assertSame([['shift', 'A shift of yours was cancelled', 'Friday 5 March, 19:00 to 07:00, Facility F1.']], $this->told($this->nurse));
        $this->assertCount(1, $this->as($this->hr)->getJson('/api/v1/hr/shifts?from=2027-03-05&status=planned')->json('data'));
        $this->assertSame(['Facility F1'], array_column($this->as($this->doctor)->getJson('/api/v1/my/shifts')->json('data'), 'facility_name'));
    }

    public function test_a_request_for_leave_says_what_it_means_before_it_is_decided(): void
    {
        $this->as($this->hr)->putJson('/api/v1/hr/staff/'.$this->mid($this->nurse).'/leave-entitlements', ['year' => 2027, 'allowances' => ['annual' => 20]])->assertOk();
        $this->as($this->hr)->postJson('/api/v1/hr/public-holidays', ['holiday_date' => '2027-03-09', 'name' => 'Invented day'])->assertCreated();
        $this->shift($this->nurse, '2027-03-10T07:00:00Z', '2027-03-10T15:00:00Z');
        DB::table('user_notifications')->delete();
        $id = $this->leave($this->nurse, '2027-03-08', '2027-03-12');
        $this->assertSame([['leave_request', 'Somebody asks for leave', 'Open Staff to see it.']], $this->told($this->hr));

        $asked = $this->as($this->hr)->getJson('/api/v1/hr/leave-requests?status=requested')->assertOk()->json('data.0');
        $this->assertEquals(['Ngozi Nurse', 4, 1, false, 16], [$asked['name'], $asked['working_days'], $asked['clashing_shifts'], $asked['mine'], $asked['allowance']['remaining']]);
        $this->as($this->hr)->postJson("/api/v1/hr/leave-requests/{$id}/decision", ['decision' => 'reject', 'note' => 'Too few people that week'])->assertOk();
        $this->assertContains(['leave_decided', 'Your leave was declined', '8 March to 12 March. Open My work to read more.'], $this->told($this->nurse));
        $mine = $this->as($this->nurse)->getJson('/api/v1/my/leave')->json('data.0');
        $this->assertSame(['rejected', 'Too few people that week', $this->hr->name, true], [$mine['status'], $mine['decision_note'], $mine['decided_by_name'], $mine['mine']]);

        // Taking back what was approved: the people who plan have to know that the days are free again.
        $again = $this->leave($this->nurse, '2027-03-15', '2027-03-15', 'annual', 'approve');
        $this->as($this->nurse)->postJson("/api/v1/my/leave/{$again}/cancel")->assertOk();
        $this->assertContains('Somebody took back approved leave', array_column($this->told($this->hr), 1));
        $this->assertCount(2, $this->as($this->hr)->getJson('/api/v1/hr/leave-requests?membership_id='.$this->mid($this->nurse))->json('data'));
        $this->assertSame([], $this->as($this->hr)->getJson('/api/v1/hr/leave-requests?membership_id='.$this->mid($this->doctor))->json('data'));
    }

    public function test_today_says_who_is_here_who_is_missing_and_who_is_away(): void
    {
        $this->shift($this->nurse, '2027-03-03T07:00:00Z', '2027-03-03T15:00:00Z');
        $this->shift($this->doctor, '2027-03-03T07:00:00Z', '2027-03-03T15:00:00Z');
        $helper = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $ill = $this->member($this->org, 'Cashier', [$this->f1->id]);
        $this->leave($ill, '2027-03-03', '2027-03-04', 'sick', 'approve');
        $clock = fn ($u, $e) => $this->as($u)->postJson('/api/v1/my/attendance', ['facility_id' => $this->f1->id, 'event' => $e])->assertCreated();
        $clock($this->nurse, 'in');
        $clock($helper, 'in');

        $day = $this->as($this->hr)->getJson('/api/v1/hr/today')->assertOk()->json('data');
        $this->assertSame(['2027-03-03', [['Ada Doctor', false], ['Ngozi Nurse', true]]], [$day['date'], collect($day['planned'])->sortBy('name')->map(fn ($s) => [$s['name'], $s['in_at'] !== null])->values()->all()]);
        $this->assertSame([$helper->name], array_column($day['also_here'], 'name'));
        $this->assertSame([['membership_id' => $this->mid($ill), 'name' => $ill->name, 'until' => '2027-03-04']], $day['on_leave'], 'That somebody is away, not which kind of leave it is.');

        $this->travel(2)->hours();
        $clock($this->nurse, 'out');
        $day = $this->as($this->hr)->getJson("/api/v1/hr/today?facility_id={$this->f1->id}")->assertOk()->json('data');
        $this->assertNotNull(collect($day['planned'])->firstWhere('name', 'Ngozi Nurse')['out_at']);
        $this->as($this->hr)->getJson("/api/v1/hr/today?facility_id={$this->f2->id}")->assertNotFound();
        $this->as($this->nurse)->getJson('/api/v1/hr/today')->assertForbidden();
    }

    public function test_everybody_sees_whether_they_are_clocked_in(): void
    {
        $state = fn () => $this->as($this->nurse)->getJson('/api/v1/my/attendance')->assertOk()->json('data');
        $this->assertSame([null, []], [$state()['here_since'], $state()['events']]);
        $this->as($this->nurse)->postJson('/api/v1/my/attendance', ['facility_id' => $this->f1->id, 'event' => 'in'])->assertCreated();
        $this->assertSame([$this->f1->id, ['in'], 'Facility F1'], [$state()['facility_id'], array_column($state()['events'], 'event'), $state()['events'][0]['facility_name']]);
        $this->travel(25)->hours();
        $this->assertNull($state()['here_since'], 'A forgotten clock-out does not count for ever.');
        $this->assertSame('Ngozi Nurse', $this->as($this->hr)->getJson('/api/v1/hr/attendance')->json('data.0.name'));
    }

    public function test_a_person_hears_that_an_appraisal_can_be_read_and_by_whom_it_is(): void
    {
        $a = $this->as($this->hr)->postJson('/api/v1/hr/staff/'.$this->mid($this->nurse).'/appraisals', ['period_start' => '2026-01-01', 'period_end' => '2026-12-31'])->assertCreated()->json('data.id');
        $this->as($this->hr)->patchJson("/api/v1/hr/appraisals/{$a}", ['ratings' => ['Teamwork' => 4], 'goals' => 'Lead a shift'])->assertOk();
        $this->assertSame([], $this->told($this->nurse));
        $this->as($this->hr)->postJson("/api/v1/hr/appraisals/{$a}/submit")->assertOk();
        $this->assertSame([['appraisal', 'Your appraisal is ready to read', 'Open My work to read it.']], $this->told($this->nurse));
        $this->assertSame($this->hr->name, $this->as($this->nurse)->getJson('/api/v1/my/appraisals')->json('data.0.appraiser_name'));
        $this->assertSame('Ngozi Nurse', $this->as($this->hr)->getJson('/api/v1/hr/appraisals')->json('data.0.name'));
    }
}
