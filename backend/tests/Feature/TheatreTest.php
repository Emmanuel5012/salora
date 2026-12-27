<?php

namespace Tests\Feature;

use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** The operating list as the theatre reads it: one day, what comes next for each operation, moving one, and who is told. */
class TheatreTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private const SIGN_IN = ['identity_confirmed', 'site_marked', 'consent_confirmed', 'allergies_checked', 'anaesthesia_check_complete'];

    private const TIME_OUT = ['team_introduced', 'patient_procedure_site_confirmed', 'antibiotic_prophylaxis_considered', 'imaging_displayed_if_needed'];

    private const SIGN_OUT = ['procedure_recorded', 'counts_correct', 'specimens_labelled', 'recovery_concerns_stated'];

    private $org;

    private $f1;

    private $f2;

    private $admin;

    private $nurse;

    private $surgeon;

    private $other;

    private $patient;

    private string $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        Carbon::setTestNow(Carbon::parse('2026-12-09 08:00:00'));        // a Wednesday, nine o'clock in Lagos
        $this->org = $this->makeOrg('Theatre Org', 'professional');
        DB::table('organizations')->where('id', $this->org->id)->update(['timezone' => 'Africa/Lagos']);
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->admin = $this->member($this->org, 'Hospital Administrator', [$this->f1->id]);
        $this->nurse = $this->member($this->org, 'Nurse', [$this->f1->id]);
        $this->surgeon = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->other = $this->member($this->org, 'Doctor', [$this->f1->id]);
        $this->patient = $this->makePatient($this->org, $this->f1);
        $this->room = $this->as($this->admin)->postJson('/api/v1/theatres', ['facility_id' => $this->f1->id, 'name' => 'Theatre 1'])->assertCreated()->json('data.id');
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

    private function mid($u): string
    {
        return $this->membershipId($this->org, $u);
    }

    private function plan(string $start, string $end, array $extra = [], $by = null): string
    {
        return $this->as($by ?? $this->nurse)->postJson('/api/v1/surgical-cases', $extra + ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'theatre_id' => $this->room, 'procedure_name' => 'Hernia repair', 'laterality' => 'left',
            'scheduled_start' => $start, 'scheduled_end' => $end, 'surgeon_membership_id' => $this->mid($this->surgeon), 'anaesthetist_membership_id' => $this->mid($this->other), 'notes' => 'Mesh on the shelf'])->assertCreated()->json('data.id');
    }

    private function show(string $id, $by = null): array
    {
        return $this->as($by ?? $this->nurse)->getJson("/api/v1/surgical-cases/{$id}")->assertOk()->json('data');
    }

    private function check(string $id, string $phase, array $items): void
    {
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$id}/checklist/{$phase}", ['items' => array_fill_keys($items, true)])->assertCreated();
    }

    public function test_a_day_is_the_hospitals_own_day_and_an_earlier_day_leaves_nothing_behind(): void
    {
        $late = $this->plan('2026-12-08T22:30:00Z', '2026-12-08T23:15:00Z');           // half past eleven at night on Tuesday in Lagos
        $night = $this->plan('2026-12-08T23:30:00Z', '2026-12-09T00:30:00Z');          // half past midnight, already Wednesday there
        $day = $this->plan('2026-12-09T09:00:00Z', '2026-12-09T10:00:00Z');
        $this->plan('2026-12-13T22:30:00Z', '2026-12-13T22:50:00Z');                   // Sunday, the last day of that week
        $gone = $this->plan('2026-12-10T09:00:00Z', '2026-12-10T10:00:00Z');
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$gone}/cancel", ['reason' => 'Has a cold'])->assertOk();

        $b = $this->as($this->nurse)->getJson('/api/v1/theatre/board')->assertOk()->json('data');
        $this->assertSame(['2026-12-09', '2026-12-09'], [$b['date'], $b['today']]);
        $this->assertSame([$night, $day], array_column($b['operations'], 'id'));
        $this->assertSame([$late], array_column($b['earlier'], 'id'), 'Planned for yesterday and never begun.');
        $this->assertSame(['2026-12-07' => 0, '2026-12-08' => 1, '2026-12-09' => 2, '2026-12-10' => 0, '2026-12-11' => 0, '2026-12-12' => 0, '2026-12-13' => 1], array_column($b['days'], 'operations', 'date'));

        $thursday = $this->as($this->nurse)->getJson('/api/v1/theatre/board?date=2026-12-10')->assertOk()->json('data');
        $this->assertSame([[$gone], []], [array_column($thursday['operations'], 'id'), $thursday['earlier']]);
        $this->as($this->member($this->org, 'Nurse', [$this->f2->id]))->getJson('/api/v1/theatre/board')->assertOk()->assertJsonPath('data.operations', []);
        $this->as($this->admin)->getJson('/api/v1/theatre/board')->assertForbidden();
        $this->assertSame([$gone], array_slice(array_column($this->as($this->nurse)->getJson("/api/v1/surgical-cases?patient_id={$this->patient->id}")->json('data'), 'id'), 1, 1), 'Of one patient: newest first.');
    }

    public function test_each_operation_says_what_comes_next_and_only_that_is_offered(): void
    {
        $id = $this->plan('2026-12-09T09:00:00Z', '2026-12-09T10:00:00Z');
        $may = fn (array $c) => array_keys(array_filter($c['allowed']));

        $c = $this->show($id, $this->surgeon);
        $this->assertSame(['consent', 'Theatre 1', $this->surgeon->name, $this->other->name, true, $this->patient->fullName()], [$c['step'], $c['theatre_name'], $c['surgeon_name'], $c['anaesthetist_name'], $c['mine'], $c['patient']['name']]);
        $this->assertNotNull($c['patient']['date_of_birth']);
        $this->assertSame($this->nurse->name, $c['planned_by_name']);
        $this->assertSame(['consent', 'move', 'cancel', 'anaesthesia'], $may($c));
        $this->assertFalse($this->show($id)['mine']);

        $this->as($this->surgeon)->postJson("/api/v1/surgical-cases/{$id}/consent")->assertOk();
        $c = $this->show($id);
        $this->assertSame(['sign_in', self::SIGN_IN, $this->surgeon->name], [$c['step'], $c['next_checklist']['items'], $c['consent_confirmed_by_name']]);
        $this->assertSame(['checklist', 'move', 'cancel', 'anaesthesia'], $may($c));

        $record = $this->as($this->other)->postJson("/api/v1/surgical-cases/{$id}/anaesthesia", ['technique' => 'general', 'asa_class' => 2])->assertCreated()->json('data.id');
        $drug = ['kind' => 'drug', 'label' => 'Propofol', 'value' => 100, 'unit' => 'mg'];
        $this->as($this->other)->postJson("/api/v1/anaesthesia-records/{$record}/events", $drug)->assertStatus(409)->assertJsonPath('error.code', 'case_not_started');
        $this->check($id, 'sign_in', self::SIGN_IN);
        $this->as($this->other)->postJson("/api/v1/anaesthesia-records/{$record}/events", $drug)->assertCreated();        // asleep before the first cut
        $c = $this->show($id);
        $this->assertSame(['time_out', $this->nurse->name, 'general'], [$c['step'], $c['checklists'][0]['confirmed_by_name'], $c['anaesthesia']['technique']]);
        $this->assertStringContainsString('2026-12-09T08:00:00', $c['checklists'][0]['confirmed_at']);
        $this->assertSame(['checklist', 'cancel', 'anaesthesia'], $may($c), 'Signed in: the plan stands.');

        $this->check($id, 'time_out', self::TIME_OUT);
        $this->assertSame(['start', ['start', 'cancel', 'anaesthesia']], [$this->show($id)['step'], $may($this->show($id))]);
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$id}/start")->assertOk();
        $c = $this->show($id);
        $this->assertSame(['sign_out', null], [$c['step'], $c['recovery']]);
        $this->assertSame(['checklist', 'anaesthesia', 'implants', 'supplies'], $may($c));
        $this->check($id, 'sign_out', self::SIGN_OUT);
        $this->assertSame(['complete', null], [$this->show($id)['step'], $this->show($id)['next_checklist']]);
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$id}/complete")->assertOk();
        $this->assertSame(['finished', ['anaesthesia', 'implants', 'supplies', 'recovery']], [$this->show($id)['step'], $may($this->show($id))]);

        $stay = $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$id}/recovery")->assertCreated()->json('data.id');
        $this->assertSame('in_recovery', $this->show($id)['step']);
        Carbon::setTestNow(Carbon::parse('2026-12-10 08:00:00'));
        $this->assertSame([$id], array_column($this->as($this->nurse)->getJson('/api/v1/theatre/board')->json('data.earlier'), 'id'), 'Still in recovery the next morning: nobody forgets them.');
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$stay}/observations", ['aldrete_score' => 10])->assertCreated();
        $r = $this->as($this->nurse)->getJson("/api/v1/surgical-cases/{$id}/recovery")->assertOk()->json('data');
        $this->assertSame([9, $this->nurse->name, $this->nurse->name], [$r['min_score'], $r['arrived_by_name'], $r['observations'][0]['recorded_by_name']]);
        $this->as($this->nurse)->postJson("/api/v1/recovery-records/{$stay}/discharge", ['to' => 'ward'])->assertOk();
        $c = $this->show($id);
        $this->assertSame(['left_recovery', 'ward'], [$c['step'], $c['recovery']['discharged_to']]);
        $this->assertSame([], $this->as($this->nurse)->getJson('/api/v1/theatre/board')->json('data.earlier'));
        $a = $this->as($this->other)->getJson("/api/v1/surgical-cases/{$id}/anaesthesia")->assertOk()->json('data');
        $this->assertSame([$this->other->name, $this->other->name], [$a['recorded_by_name'], $a['events'][0]['recorded_by_name']]);
    }

    public function test_an_operation_moves_until_the_patient_is_signed_in_and_the_team_is_told(): void
    {
        $bells = fn ($u) => DB::table('user_notifications')->where('user_id', $u->id)->orderBy('created_at')->orderBy('id')->pluck('title')->all();
        $id = $this->plan('2026-12-10T09:00:00Z', '2026-12-10T10:00:00Z', [], $this->surgeon);
        $this->assertSame([[], ['You are planned for an operation']], [$bells($this->surgeon), $bells($this->other)], 'Who planned it knows.');
        $bell = DB::table('user_notifications')->where('user_id', $this->other->id)->first();
        $this->assertSame(['Thursday 10 December, 10:00, Theatre 1.', 'surgical_case', $id], [$bell->body, $bell->entity_type, $bell->entity_id], 'The hospital\'s own time, and nothing about the patient.');
        $this->as($this->surgeon)->postJson("/api/v1/surgical-cases/{$id}/consent")->assertOk();

        // Half an hour later overlaps with itself, which is no clash.
        $this->as($this->nurse)->patchJson("/api/v1/surgical-cases/{$id}", ['scheduled_start' => '2026-12-10T09:30:00Z', 'scheduled_end' => '2026-12-10T10:30:00Z'])->assertOk()
            ->assertJsonPath('data.consent_confirmed', true)->assertJsonPath('data.anaesthetist_membership_id', $this->mid($this->other));
        $this->assertSame(['An operation of yours has moved'], $bells($this->surgeon));

        $second = $this->plan('2026-12-10T12:00:00Z', '2026-12-10T13:00:00Z', ['patient_id' => $this->makePatient($this->org, $this->f1)->id]);
        $this->as($this->nurse)->patchJson("/api/v1/surgical-cases/{$id}", ['scheduled_start' => '2026-12-10T12:30:00Z', 'scheduled_end' => '2026-12-10T13:30:00Z'])->assertStatus(409)->assertJsonPath('error.code', 'schedule_conflict');
        $this->as($this->nurse)->patchJson("/api/v1/surgical-cases/{$id}", ['scheduled_start' => '2026-12-10T12:30:00Z'])->assertStatus(422);
        $this->as($this->nurse)->patchJson("/api/v1/surgical-cases/{$id}", ['anaesthetist_membership_id' => $this->mid($this->nurse)])->assertOk()->assertJsonPath('data.procedure_name', 'Hernia repair');
        $this->assertContains('Another person takes over an operation', $bells($this->other));
        $this->assertCount(1, array_keys($bells($this->surgeon), 'An operation of yours has moved'), 'Neither the time nor the room changed.');
        $this->as($this->nurse)->patchJson("/api/v1/surgical-cases/{$id}", ['anaesthetist_membership_id' => null])->assertOk()->assertJsonPath('data.anaesthetist_membership_id', null);
        $this->as($this->member($this->org, 'Nurse', [$this->f2->id]))->patchJson("/api/v1/surgical-cases/{$id}", ['anaesthetist_membership_id' => null])->assertNotFound();

        $this->check($id, 'sign_in', self::SIGN_IN);
        $this->as($this->nurse)->patchJson("/api/v1/surgical-cases/{$id}", ['scheduled_start' => '2026-12-11T09:00:00Z', 'scheduled_end' => '2026-12-11T10:00:00Z'])->assertStatus(409)->assertJsonPath('error.code', 'checklist_started');
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$second}/cancel", ['reason' => 'Has eaten'])->assertOk();
        $this->assertContains('An operation of yours was cancelled', $bells($this->surgeon));
    }

    public function test_the_people_and_the_things_that_can_be_chosen(): void
    {
        $people = $this->as($this->nurse)->getJson("/api/v1/theatre/staff?facility_id={$this->f1->id}")->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$this->mid($this->surgeon), $this->mid($this->other)], array_column(array_slice($people, 0, 2), 'membership_id'), 'Doctors first.');
        $mine = collect($people)->firstWhere('is_you', true);
        $this->assertSame([$this->mid($this->nurse), false], [$mine['membership_id'], $mine['doctor']]);
        $this->assertNotContains($this->mid($this->admin), array_column($people, 'membership_id'));
        $this->as($this->nurse)->getJson("/api/v1/theatre/staff?facility_id={$this->f2->id}")->assertNotFound();

        $this->inTenant($this->org, function () {
            $stock = app(InventoryService::class);
            $store = StockLocation::query()->create(['facility_id' => $this->f1->id, 'name' => 'Main store', 'type' => 'store']);
            $near = StockLocation::query()->create(['facility_id' => $this->f1->id, 'name' => 'Theatre shelf', 'type' => 'theatre']);
            foreach ([['SUT', 'Suture', 'consumable', $store, 5, null], ['GAU', 'Gauze', 'consumable', $near, 8, null], ['MOR', 'Morphine', 'medication', $near, 3, null], ['OLD', 'Old glue', 'consumable', $near, 3, '2026-12-01']] as [$code, $name, $type, $where, $n, $until]) {
                $item = InventoryItem::query()->create(['code' => $code, 'name' => $name, 'type' => $type, 'unit' => 'each', 'track_expiry' => false]);
                $stock->receive($item->refresh(), $where, (string) $n, InventoryBatch::query()->create(['item_id' => $item->id, 'batch_number' => "L-{$code}", 'expiry_date' => $until]), 'opening', $this->nurse);
            }
        });
        $shelf = $this->as($this->nurse)->getJson("/api/v1/theatre/stock?facility_id={$this->f1->id}")->assertOk()->json('data');
        $this->assertSame([['Gauze', 'Theatre shelf', 8], ['Suture', 'Main store', 5]], array_map(fn ($r) => [$r['name'], $r['location'], $r['quantity']], $shelf), 'The nearest shelf first; no medicines and nothing that has expired.');
        $this->as($this->nurse)->getJson("/api/v1/theatre/stock?facility_id={$this->f1->id}&q=sut")->assertOk()->assertJsonCount(1, 'data');

        $id = $this->plan('2026-12-09T09:00:00Z', '2026-12-09T10:00:00Z');
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$id}/consent")->assertOk();
        $this->check($id, 'sign_in', self::SIGN_IN);
        $this->check($id, 'time_out', self::TIME_OUT);
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$id}/start")->assertOk();
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$id}/supplies", ['location_id' => $shelf[0]['location_id'], 'item_id' => $shelf[0]['item_id'], 'quantity' => 2])->assertCreated();
        $this->assertSame(['Gauze', 'each', 'L-GAU', $this->nurse->name], array_values(collect($this->as($this->nurse)->getJson("/api/v1/surgical-cases/{$id}/supplies")->json('data.0'))->only(['item', 'unit', 'batch_number', 'issued_by_name'])->all()));
        $this->as($this->nurse)->postJson("/api/v1/surgical-cases/{$id}/implants", ['device_name' => 'Mesh', 'lot_number' => 'M-1'])->assertCreated();
        $this->assertSame($this->nurse->name, $this->as($this->nurse)->getJson("/api/v1/surgical-cases/{$id}/implants")->json('data.0.implanted_by_name'));
        $this->assertSame([1, 1], [$this->show($id)['supplies'], $this->show($id)['implants']]);
    }

    public function test_rooms_are_set_up_by_whoever_sets_up_the_hospital(): void
    {
        $this->as($this->admin)->getJson('/api/v1/theatres')->assertOk()->assertJsonPath('data.0.name', 'Theatre 1');
        $this->as($this->nurse)->patchJson("/api/v1/theatres/{$this->room}", ['is_active' => false])->assertForbidden();
        $this->as($this->admin)->postJson('/api/v1/theatres', ['facility_id' => $this->f1->id, 'name' => 'Theatre 2'])->assertCreated();
        $this->as($this->admin)->patchJson("/api/v1/theatres/{$this->room}", ['name' => 'Theatre 2'])->assertStatus(422);
        $this->as($this->admin)->patchJson("/api/v1/theatres/{$this->room}", ['name' => 'Main theatre', 'is_active' => false])->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.name', 'Main theatre');
        $this->as($this->nurse)->postJson('/api/v1/surgical-cases', ['facility_id' => $this->f1->id, 'patient_id' => $this->patient->id, 'theatre_id' => $this->room, 'procedure_name' => 'Hernia repair',
            'scheduled_start' => '2026-12-10T09:00:00Z', 'scheduled_end' => '2026-12-10T10:00:00Z', 'surgeon_membership_id' => $this->mid($this->surgeon)])->assertNotFound()->assertJsonPath('error.code', 'theatre_not_found');
        $this->as($this->member($this->org, 'Facility Manager', [$this->f2->id]))->patchJson("/api/v1/theatres/{$this->room}", ['is_active' => true])->assertNotFound();
    }

    public function test_those_who_operate_see_the_allergies_and_a_death_cancels_what_was_planned(): void
    {
        $elsewhere = $this->makePatient($this->org, $this->f2);
        $this->as($this->surgeon)->getJson("/api/v1/patients/{$elsewhere->id}/medical-history")->assertNotFound();
        $id = $this->plan('2026-12-10T09:00:00Z', '2026-12-10T10:00:00Z', ['patient_id' => $elsewhere->id]);
        $this->as($this->surgeon)->getJson("/api/v1/patients/{$elsewhere->id}/medical-history")->assertOk();

        $this->as($this->surgeon)->postJson("/api/v1/patients/{$elsewhere->id}/death", ['facility_id' => $this->f1->id, 'died_at' => now()->subHour()->toIso8601String(), 'place' => 'home'])->assertCreated()->assertJsonPath('data.effects.operations_cancelled', 1);
        $this->assertSame(['cancelled', 'Patient deceased'], [$this->show($id)['status'], $this->show($id)['cancel_reason']]);
    }
}
