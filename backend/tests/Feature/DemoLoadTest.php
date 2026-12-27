<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Laboratory\Models\LabRequest;
use App\Modules\Platform\Demo\DemoHospital;
use App\Modules\Platform\Demo\DemoStock;
use App\Modules\Platform\Demo\DemoTheatre;
use App\Modules\Platform\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** "Load demo data" in the administration portal: one demo hospital with work in every department, a new day each time it is loaded on a new day, and no other hospital touched. */
class DemoLoadTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');       // the demo keeps pictures with its examinations
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seedReferenceData();
        Carbon::setTestNow(Carbon::parse('2026-12-26 10:00:00'));       // a morning, so that "today" does not end while the test runs
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function load(array $body = [])
    {
        return $this->actingAsMember($this->platformUser('platform_admin'))->postJson('/api/v1/platform/demo/load', $body);
    }

    /** @return array<string, int> rows of every table, without the ones that only say that somebody looked or pressed */
    private function rows(): array
    {
        $tables = array_diff(array_map(fn ($t) => $t['name'], DB::getSchemaBuilder()->getTables(DB::getSchemaBuilder()->getCurrentSchemaName())), ['audit_logs', 'cache', 'cache_locks', 'personal_access_tokens', 'login_logs', 'sessions', 'users']);

        return array_combine($tables, array_map(fn ($t) => DB::table($t)->count(), $tables));
    }

    private function open(): array
    {
        $org = app(DemoHospital::class)->find();
        $n = fn (string $table, string $status) => DB::table($table)->where('organization_id', $org->id)->where('status', $status)->count();

        return ['waiting' => DB::table('queue_entries')->where('organization_id', $org->id)->whereDate('queue_date', now()->format('Y-m-d'))->where('status', 'waiting')->count(),
            'visits' => $n('encounters', 'open'), 'in a bed' => $n('admissions', 'admitted'), 'free beds' => $n('beds', 'available'), 'beds being cleaned' => $n('beds', 'cleaning'), 'beds out of use' => $n('beds', 'out_of_service'), 'emergency' => $n('ed_visits', 'waiting') + $n('ed_visits', 'waiting_triage'),
            'dangerous results' => $n('critical_result_alerts', 'open'), 'asked for a time' => $n('appointments', 'requested'), 'booked' => DB::table('appointments')->where('organization_id', $org->id)->where('status', 'confirmed')->where('starts_at', '>', now())->count(),
            'laboratory' => $this->inTenant($org, fn () => array_combine(LabRequest::STEPS, array_map(fn ($s) => LabRequest::query()->needing($s)->count(), LabRequest::STEPS)))];
    }

    public function test_the_first_load_creates_a_hospital_with_work_in_every_department(): void
    {
        $d = $this->load()->assertOk()->json('data');
        $this->assertTrue($d['created']);
        $this->assertSame([], $d['not_loaded']);
        $this->assertSame(['patients' => 21, 'visits' => 11, 'laboratory requests' => 7, 'imaging requests' => 7, 'emergency visits' => 7, 'hospital stays' => 4, 'operations' => 9, 'prescriptions' => 10, 'medicine records' => 11, 'handovers' => 3, 'appointments' => 13, 'bills' => 6,
            'requests for supplies' => 3, 'orders to suppliers' => 3, 'staff shifts' => 124, 'leave requests' => 5], $d['added']);
        $this->assertSame('DEMO Salora Teaching Hospital', $d['organization']['name']);
        $this->assertSame('0', ini_get('max_execution_time'), 'A process without a time limit is not given one.');
        $this->assertCount(16, $d['accounts']);
        $this->assertGreaterThanOrEqual(20, strlen($d['password']));

        $this->assertEquals(['waiting' => 5, 'visits' => 9, 'in a bed' => 4, 'free beds' => 8, 'beds being cleaned' => 1, 'beds out of use' => 1, 'emergency' => 3, 'dangerous results' => 2, 'asked for a time' => 6, 'booked' => 2,
            'laboratory' => ['collect' => 1, 'receive' => 1, 'enter' => 3, 'verify' => 2]], $this->open());
        $this->assertSame(['bank_transfer', 'card_pos', 'cash'], DB::table('payments')->orderBy('method')->pluck('method')->all());
        $this->assertSame(1, DB::table('invoices')->where('status', 'draft')->count());
        $this->assertSame(5, DB::table('prescriptions')->where('status', 'verified')->count());
        $this->assertSame(3, DB::table('patient_allergies')->count());
        $this->assertSame(1, DB::table('referrals')->where('status', 'issued')->count());
        $this->assertSame(3, DB::table('beds')->where('status', 'occupied')->distinct()->count('ward_id'), 'Someone is in every ward.');
        $this->assertSame([1200000, 1200000, 1500000, 2000000], DB::table('bed_day_charges')->orderBy('rate_minor')->pluck('rate_minor')->map(fn ($r) => (int) $r)->all(), 'A day each, at the price of their ward.');

        // Nobody verified their own result, and nothing came from outside the ordinary rules.
        $this->assertSame(0, DB::table('lab_result_verifications as v')->join('lab_results as r', 'r.request_item_id', '=', 'v.request_item_id')->whereColumn('r.entered_by', 'v.verified_by')->count());
        $this->assertSame(0, Artisan::call('audit:verify'), 'Both audit trails are whole.');

        // The hospital's trail names the demo staff; the platform's names who pressed the button. The password is on neither.
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'platform.organization.demo_loaded')->whereNull('organization_id')->whereNotNull('actor_user_id')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('changes', 'like', '%'.$d['password'].'%')->count());
    }

    public function test_the_hr_office_has_a_roster_people_at_work_and_things_to_decide(): void
    {
        $this->load()->assertOk()->assertJsonPath('data.not_loaded', []);
        $org = app(DemoHospital::class)->find();
        $as = fn (string $role) => $this->actingAsMember(User::query()->where('email', DemoHospital::email($role))->firstOrFail(), $org);
        $hr = fn (string $path) => $as('Human Resources Officer')->getJson("/api/v1/hr/{$path}")->assertOk()->json('data');

        $day = $hr('today');
        $here = collect($day['planned'])->mapWithKeys(fn ($s) => [$s['name'].' '.$s['kind'] => $s['in_at'] !== null]);
        $this->assertGreaterThanOrEqual(3, count($day['planned']), 'Somebody is planned on every day of the week.');
        $this->assertTrue($here->contains(true));
        $this->assertSame(['Demo Accountant'], array_column($day['also_here'], 'name'));
        $this->assertSame(['Demo Cashier'], array_column($day['on_leave'], 'name'));

        $people = collect($hr('staff'));
        $this->assertCount(14, $people);
        $this->assertSame([['Demo Pharmacist'], ['Demo Nurse']], [$people->where('licence_expired', true)->pluck('name')->all(), $people->where('licence_ends_soon', true)->pluck('name')->all()]);
        $asked = collect($hr('leave-requests?status=requested'))->keyBy('name');
        $this->assertSame(['Demo Nurse', 'Demo Pharmacist'], $asked->keys()->sort()->values()->all());
        $this->assertGreaterThan(0, $asked['Demo Nurse']['clashing_shifts'], 'There is something to think about.');
        $this->assertEquals([['Demo Cashier', 'expired'], ['Demo Nurse', 'expiring'], ['Demo Receptionist', 'missing']], collect($hr('training/compliance')['gaps'])->sortBy('name')->map(fn ($g) => [$g['name'], $g['status']])->values()->all());
        $this->assertSame(['acknowledged', 'draft', 'submitted'], collect($hr('appraisals'))->pluck('status')->sort()->values()->all());
        $this->assertSame(['approved'], array_column($as('Doctor')->getJson('/api/v1/my/leave')->json('data'), 'status'));

        // Two weeks later: the roster goes on, the licence that ends soon still does, and nobody is stuck at work since the last visit.
        $shifts = DB::table('shifts')->count();
        $this->travel(14)->days();
        $this->load()->assertOk()->assertJsonPath('data.not_loaded', []);
        $this->assertGreaterThan($shifts, DB::table('shifts')->count());
        $this->assertSame(['Demo Nurse'], collect($hr('staff'))->where('licence_ends_soon', true)->pluck('name')->all());
        $this->assertGreaterThanOrEqual(3, count($hr('today')['planned']));
    }

    public function test_the_accounts_work_and_the_patient_sees_their_own_care(): void
    {
        $d = $this->load()->assertOk()->json('data');
        foreach (['doctor', 'laboratory-scientist'] as $who) {
            $this->postJson('/api/v1/auth/login', ['email' => "demo.{$who}@salora-demo.example.test", 'password' => $d['password'], 'device_name' => 'demo'])->assertOk();
        }
        $token = $this->postJson('/api/v1/patient/login', ['email' => DemoHospital::PATIENT_EMAIL, 'password' => $d['password'], 'device_name' => 'demo'])->assertOk()->json('data.token') ?? '';
        $this->assertNotSame('', $token);
        $this->app['auth']->forgetGuards();
        foreach (['appointments' => 2, 'prescriptions' => 1, 'bills' => 1, 'lab-results' => 1] as $page => $rows) {
            $this->assertCount($rows, $this->withToken($token)->getJson("/api/v1/patient/{$page}")->assertOk()->json('data'), $page);
        }
    }

    public function test_pressing_it_again_the_same_day_adds_nothing_and_keeps_the_password(): void
    {
        $password = $this->load()->json('data.password');
        $before = $this->rows();
        Carbon::setTestNow(now()->addMinutes(5));

        $d = $this->load()->assertOk()->json('data');
        $this->assertFalse($d['created']);
        $this->assertNull($d['password']);
        $this->assertSame([], $d['added']);
        $this->assertSame([], $d['not_loaded']);
        $this->assertSame(['anaesthesia_events' => $before['anaesthesia_events'] + 3], array_diff_assoc($this->rows(), $before), 'Only the operation that is going on goes on: the readings of these five minutes.');
        $this->postJson('/api/v1/auth/login', ['email' => 'demo.nurse@salora-demo.example.test', 'password' => $password, 'device_name' => 'demo'])->assertOk();
    }

    public function test_a_later_day_finishes_what_was_open_and_brings_new_work(): void
    {
        $this->load()->assertOk();
        $day = $this->open();
        $org = app(DemoHospital::class)->find();
        Carbon::setTestNow(now()->addHours(80));
        Artisan::call('platform:expire-demos');
        $this->assertSame('suspended', $org->fresh()->status);

        $d = $this->load()->assertOk()->json('data');
        $this->assertFalse($d['created']);
        $this->assertSame([], $d['not_loaded']);
        $this->assertSame(['visits' => 10, 'laboratory requests' => 6, 'imaging requests' => 5, 'emergency visits' => 7, 'hospital stays' => 4, 'operations' => 9, 'prescriptions' => 9, 'medicine records' => 11, 'handovers' => 3, 'appointments' => 13, 'bills' => 2, 'staff shifts' => 20], $d['added']);
        $this->assertEquals($day, $this->open(), 'Every department looks as full as on the first day, and nothing of the old day is left open.');
        $this->assertSame(21, DB::table('patients')->count(), 'The same people come back.');
        $this->assertSame('verified', $org->fresh()->status);
        $this->assertEqualsWithDelta(72 * 3600, now()->diffInSeconds($org->fresh()->demo_expires_at, false), 60);
        $this->assertSame(0, DB::table('encounters')->where('status', 'open')->where('started_at', '<', now()->startOfDay())->count());
    }

    public function test_the_next_day_some_stays_go_on_and_others_have_ended(): void
    {
        $this->load()->assertOk();
        $first = $this->open();
        $id = fn (string $last) => DB::table('patients')->where('last_name', $last)->value('id');
        Carbon::setTestNow(now()->addDay());
        $this->assertSame([], $this->load()->assertOk()->json('data.not_loaded'));

        $this->assertSame(array_intersect_key($first, ['in a bed' => 1, 'free beds' => 1, 'beds being cleaned' => 1, 'beds out of use' => 1]), array_intersect_key($this->open(), ['in a bed' => 1, 'free beds' => 1, 'beds being cleaned' => 1, 'beds out of use' => 1]));
        $this->assertSame(['admitted'], DB::table('admissions')->where('patient_id', $id('Placeholder'))->pluck('status')->all(), 'Still here after one night.');
        $this->assertSame(2, DB::table('bed_day_charges as c')->join('admissions as a', 'a.id', '=', 'c.admission_id')->where('a.patient_id', $id('Placeholder'))->count());
        $this->assertSame(['discharged', 'admitted'], DB::table('admissions')->where('patient_id', $id('Exampleton'))->orderBy('number')->pluck('status')->all(), 'One stay to read back, and one that goes on.');
    }

    /** @return array<string, int> what the ward screens show of today */
    private function nursing(): array
    {
        $today = fn (string $table, string $when) => DB::table($table)->where($when, '>=', now()->startOfDay());

        return ['doses' => $today('medication_administrations', 'administered_at')->count(), 'corrected' => $today('medication_administrations', 'administered_at')->whereNotNull('corrects_id')->count(),
            'rounds going on' => DB::table('ward_rounds')->whereNull('ended_at')->count(), 'rounds ended' => $today('ward_rounds', 'started_at')->whereNotNull('ended_at')->count(),
            'handovers' => $today('ward_handovers', 'handed_over_at')->count(), 'waiting' => $today('ward_handovers', 'handed_over_at')->whereNull('acknowledged_at')->count()];
    }

    private const NURSING = ['doses' => 11, 'corrected' => 1, 'rounds going on' => 1, 'rounds ended' => 1, 'handovers' => 3, 'waiting' => 1];

    public function test_the_wards_have_medicines_rounds_and_a_handover_that_waits_for_the_nurse(): void
    {
        $this->load()->assertOk();
        $this->assertSame(self::NURSING, $this->nursing());
        $org = app(DemoHospital::class)->find();
        $nurse = User::query()->where('email', 'demo.nurse@salora-demo.example.test')->firstOrFail();
        $ward = DB::table('wards')->where('name', 'DEMO General Ward')->value('id');

        $chart = $this->actingAsMember($nurse, $org)->getJson("/api/v1/wards/{$ward}/medicines")->assertOk()->json('data.0');
        $this->assertSame('Aspirin', $chart['allergies'][0]['allergen']);
        $this->assertEqualsCanonicalizing(['DEMO Insulin' => 'current', 'DEMO Paracetamol' => 'current', 'DEMO Amoxicillin' => 'stopped'], array_column($chart['medicines'], 'state', 'name'));
        $stopped = collect($chart['medicines'])->firstWhere('name', 'DEMO Amoxicillin');
        $this->assertSame(['Demo Doctor', 1], [$stopped['stopped_by'], $stopped['entries_count']], 'Given once, then stopped by the doctor.');
        $insulin = collect($chart['medicines'])->firstWhere('name', 'DEMO Insulin');
        $this->assertSame('8 units', $insulin['last_given']['dose_given'], 'The corrected entry counts, not the wrong one.');

        // The nurse of the day can take over from the night; the night nurse wrote it and cannot.
        $waiting = collect($this->getJson("/api/v1/wards/{$ward}/handovers")->assertOk()->json('data'))->firstWhere('acknowledged_at', null);
        $this->assertFalse($waiting['is_yours']);
        $this->postJson("/api/v1/ward-handovers/{$waiting['id']}/acknowledge")->assertOk();
        // A controlled medicine can be witnessed: there is a second nurse to do it.
        $this->assertContains('Demo Night Nurse', array_column($this->getJson('/api/v1/medication-administrations/witnesses?facility_id='.DB::table('wards')->where('id', $ward)->value('facility_id'))->assertOk()->json('data'), 'name'));
    }

    public function test_the_next_day_the_same_stay_goes_on_with_its_medicines(): void
    {
        $this->load()->assertOk();
        $stay = DB::table('admissions as a')->join('patients as p', 'p.id', '=', 'a.patient_id')->where('p.last_name', 'Placeholder')->first(['a.id', 'a.encounter_id']);
        Carbon::setTestNow(now()->addDay());
        $this->assertSame([], $this->load()->assertOk()->json('data.not_loaded'));

        $this->assertSame(['doses' => 10] + self::NURSING, $this->nursing(), 'A new day on the wards, and yesterday\'s round is over. What was stopped is not given again.');
        $this->assertSame('open', DB::table('encounters')->where('id', $stay->encounter_id)->value('status'), 'The visit goes on for as long as the stay.');
        $this->assertSame(1, DB::table('prescriptions')->where('encounter_id', $stay->encounter_id)->count(), 'Ordered once, given on both days.');
        $this->assertSame(6, DB::table('medication_administrations as m')->join('prescription_items as i', 'i.id', '=', 'm.prescription_item_id')->join('prescriptions as p', 'p.id', '=', 'i.prescription_id')->where('p.encounter_id', $stay->encounter_id)->count());
        $this->assertSame(0, DB::table('encounters as e')->join('admissions as a', 'a.encounter_id', '=', 'e.id')->where('a.status', 'discharged')->where('e.status', 'open')->count());
    }

    public function test_a_demo_made_before_the_nursing_screens_gets_their_records_in_the_same_hospital(): void
    {
        $this->load()->assertOk();
        $org = app(DemoHospital::class)->find();
        // How a demo from an earlier version looks: people in a bed without a visit, no second nurse and three medicines fewer.
        DB::table('admissions')->update(['encounter_id' => null]);
        DB::table('ward_handovers')->whereNull('acknowledged_at')->update(['handed_over_at' => now()->subDays(2)]);
        $night = User::query()->where('email', 'demo.night-nurse@salora-demo.example.test')->firstOrFail();
        DB::table('users')->where('id', $night->id)->update(['email' => 'someone.else@example.test']);
        DB::table('medications')->where('generic_name', 'DEMO Insulin')->update(['generic_name' => 'Another one', 'code' => 'OTHER']);
        DB::table('inventory_items')->where('code', 'DEMO-INSUL100')->update(['code' => 'OTHER']);

        $d = $this->load()->assertOk()->json('data');
        $this->assertFalse($d['created']);
        $this->assertSame([], $d['not_loaded']);
        $this->assertSame(['visits' => 4, 'prescriptions' => 4, 'medicine records' => 11, 'handovers' => 1, 'staff shifts' => 14], $d['added'], 'Each stay gets the visit its orders belong to.');
        $this->assertSame($org->id, app(DemoHospital::class)->find()->id);
        $this->assertSame(0, DB::table('admissions')->whereNull('encounter_id')->count());
        $this->assertSame(1, DB::table('medications')->where('generic_name', 'DEMO Insulin')->count());
        $this->assertSame(1, DB::table('users')->where('email', 'demo.night-nurse@salora-demo.example.test')->count());
        $this->assertSame(1, DB::table('ward_handovers')->where('handed_over_at', '>=', now()->startOfDay())->whereNull('acknowledged_at')->count());
    }

    public function test_visits_show_a_prescription_with_repeats_and_one_the_pharmacy_sent_back(): void
    {
        $this->load()->assertOk();
        $org = app(DemoHospital::class)->find();
        $doctor = User::query()->where('email', 'demo.doctor@salora-demo.example.test')->firstOrFail();
        $of = fn (string $last) => collect($this->actingAsMember($doctor, $org)->getJson('/api/v1/patients/'.DB::table('patients')->where('last_name', $last)->value('id').'/prescriptions')->assertOk()->json('data'));
        $shown = function () use ($of) {
            $again = $of('Samplewoman')->firstWhere('items.0.medication_name', 'DEMO Amlodipine');
            $this->assertSame([3, 28, 'issued', true], [$again['repeats_left'], $again['repeat_interval_days'], $again['status'], $again['allowed']['revise']]);
            $back = $of('Examplecase')->firstWhere('status', 'rejected');
            $this->assertStringStartsWith('Ten capsules a day', $back['rejected_because']);
            $this->assertTrue($back['allowed']['again'], 'The doctor has something to answer.');
        };
        $shown();

        // A demo of an earlier version, from the same day: the visits are there, these two prescriptions and their medicine are not.
        $gone = DB::table('prescription_items as i')->join('prescriptions as p', 'p.id', '=', 'i.prescription_id')->where(fn ($q) => $q->where('i.medication_name', 'DEMO Amlodipine')->orWhere('p.status', 'rejected'))->pluck('p.id');
        $this->assertCount(2, $gone);
        DB::table('medications')->where('generic_name', 'DEMO Amlodipine')->update(['generic_name' => 'Another one', 'code' => 'OTHER']);
        DB::table('prescription_items')->whereIn('prescription_id', $gone)->update(['medication_id' => DB::table('medications')->where('code', 'OTHER')->value('id'), 'medication_name' => 'Another one']);
        DB::table('inventory_items')->where('code', 'DEMO-AMLO5')->update(['code' => 'OTHER']);
        $d = $this->load()->assertOk()->json('data');
        $this->assertSame([[], ['prescriptions' => 2]], [$d['not_loaded'], $d['added']]);
        $shown();
        $this->assertSame(1, DB::table('medications')->where('generic_name', 'DEMO Amlodipine')->count());
    }

    public function test_the_appointments_show_what_patients_booked_online_and_a_new_person_can_be_registered_from_it(): void
    {
        $this->load()->assertOk();
        $org = app(DemoHospital::class)->find();
        $as = fn (string $who) => $this->actingAsMember(User::query()->where('email', "demo.{$who}@salora-demo.example.test")->firstOrFail(), $org);
        $online = fn () => $as('doctor')->getJson('/api/v1/appointments/online')->assertOk()->json('data');
        $this->assertSame([['Kelechi Demonewcomer', 'new'], ['Adaeze Demopatient', 'new']], array_map(fn ($b) => [$b['name'], $b['status']], $online()));

        // A demo of an earlier version has only the booking of the patient who is known already.
        DB::table('schedule_slots')->whereIn('id', DB::table('booking_requests')->where('id', $online()[0]['id'])->pluck('slot_id'))->update(['status' => 'open']);
        DB::table('booking_requests')->where('id', $online()[0]['id'])->delete();
        DB::table('patient_accounts')->where('email', 'demo.newcomer@salora-demo.example.test')->delete();
        $this->assertSame([[], []], [($d = $this->load()->assertOk()->json('data'))['not_loaded'], $d['added']]);
        $this->assertCount(2, $online());

        $id = $online()[0]['id'];
        $as('receptionist')->postJson("/api/v1/marketplace/booking-requests/{$id}/decision", ['decision' => 'confirm'])->assertOk();
        $as('receptionist')->getJson("/api/v1/marketplace/booking-requests/{$id}/patient-matches")->assertOk()->assertJsonPath('data', []);
        $as('receptionist')->postJson("/api/v1/marketplace/booking-requests/{$id}/patient", ['register_new' => true])->assertOk();
        $this->assertSame(['Adaeze Demopatient'], array_column($online(), 'name'));
        $this->assertSame(1, DB::table('appointments as a')->join('patients as p', 'p.id', '=', 'a.patient_id')->where('p.last_name', 'Demonewcomer')->where('a.status', 'confirmed')->count());
    }

    public function test_the_stores_have_something_at_every_step_and_a_later_day_brings_back_what_was_dealt_with(): void
    {
        $this->load()->assertOk();
        $org = app(DemoHospital::class)->find();
        $facility = DB::table('facilities')->where('organization_id', $org->id)->where('code', 'DEMO1')->value('id');
        $as = fn (string $role) => $this->actingAsMember(User::query()->where('email', DemoHospital::email($role))->firstOrFail(), $org);
        $look = fn () => collect($as('Inventory Manager')->getJson("/api/v1/inventory/overview?facility_id={$facility}")->assertOk()->json('data'))->keyBy('code');
        $statuses = fn (string $table) => DB::table($table)->where('organization_id', $org->id)->orderBy('status')->pluck('status')->countBy()->all();

        $stock = $look();
        $this->assertSame(['160.000', true, '400.000'], [$stock['DEMO-SYR5']['on_hand'], $stock['DEMO-SYR5']['low'], $stock['DEMO-SYR5']['on_order']], 'Running low, and more is on its way.');
        $this->assertSame(['0.000', true, 'DEMO Ward Cupboard'], [$stock['DEMO-SUTURE']['on_hand'], $stock['DEMO-CANN20']['low'], $stock['DEMO-GLOVE']['places'][1]['name']]);
        $this->assertSame(['22.000', true, true], [$stock['DEMO-TAPE']['on_hand'], $stock['DEMO-MASK']['expires_soon'], $stock['DEMO-GAUZE']['expires_soon']]);
        $this->assertSame([['approved' => 1, 'ordered' => 1, 'submitted' => 1], ['draft' => 1, 'partially_received' => 1, 'received' => 1]], [$statuses('purchase_requests'), $statuses('purchase_orders')]);
        $this->assertSame([], $this->inTenant($org, fn () => app(InventoryService::class)->reconcile()));

        // The administrator can decide what the inventory manager asked for: the demo shows both sides.
        $draft = DB::table('purchase_orders')->where('organization_id', $org->id)->where('status', 'draft')->value('id');
        $as('Inventory Manager')->postJson("/api/v1/purchase-orders/{$draft}/approve")->assertForbidden();
        $as('Hospital Administrator')->postJson("/api/v1/purchase-orders/{$draft}/approve")->assertOk();
        $waiting = DB::table('purchase_requests')->where('organization_id', $org->id)->where('status', 'submitted')->value('id');
        $as('Hospital Administrator')->postJson("/api/v1/purchase-requests/{$waiting}/decision", ['decision' => 'reject', 'note' => 'Not now'])->assertOk();

        Carbon::setTestNow(now()->addDays(3));
        $d = $this->load()->assertOk()->json('data');
        $this->assertSame([], $d['not_loaded']);
        $this->assertSame([1, 1], [$d['added']['requests for supplies'], $d['added']['orders to suppliers']], 'Only what was dealt with is brought back.');
        $this->assertSame('4.000', $look()['DEMO-MASK']['expired'], 'What was about to expire has expired, and can be taken out.');
        $store = DB::table('stock_locations')->where('organization_id', $org->id)->where('name', 'DEMO Central Store')->value('id');
        $as('Inventory Manager')->postJson('/api/v1/stock/write-off-expired', ['location_id' => $store])->assertOk()->assertJsonPath('data.batches_written_off', 1);
        $this->load()->assertOk();
        $this->assertSame(['0.000', true], [$look()['DEMO-MASK']['expired'], $look()['DEMO-MASK']['expires_soon']]);
    }

    public function test_the_imaging_department_has_work_at_every_step_and_the_doctor_can_read_a_report(): void
    {
        $this->load()->assertOk();
        $org = app(DemoHospital::class)->find();
        $as = fn (string $role) => $this->actingAsMember(User::query()->where('email', DemoHospital::email($role))->firstOrFail(), $org);
        $counts = fn () => $as('Radiologist')->getJson('/api/v1/imaging-requests?needs=open&counts=1')->assertOk()->json('counts');
        $steps = ['open' => 5, 'examine' => 2, 'finish' => 1, 'report' => 1, 'sign' => 1];

        $this->assertSame($steps, $counts());
        $as('Radiologist')->getJson('/api/v1/imaging-requests?needs=open')->assertJsonPath('data.0.patient.name', 'Grace Mockpatient')->assertJsonPath('data.0.priority', 'stat');
        $ready = collect($as('Doctor')->getJson('/api/v1/imaging-requests?mine=1')->assertOk()->json('data'))->where('status', 'reported')->pluck('id', 'patient.name');
        $this->assertCount(2, $ready);
        $as('Doctor')->getJson("/api/v1/imaging-requests/{$ready['Kemi Exampleton']}")->assertOk()->assertJsonPath('data.report.kind', 'amendment')->assertJsonPath('data.report.signed_by_name', 'Demo Radiologist');
        $file = $as('Doctor')->getJson("/api/v1/imaging-requests/{$ready['Adaeze Demopatient']}")->assertOk()->json('data.files.0.id');
        $as('Doctor')->get("/api/v1/imaging-files/{$file}")->assertOk()->assertHeader('Content-Type', 'image/png');

        // A test server that was started again has lost its files: loading the demo brings the picture back.
        Storage::disk('local')->deleteDirectory('imaging');
        $as('Doctor')->getJson("/api/v1/imaging-files/{$file}")->assertStatus(410);
        $this->assertSame([], $this->load()->assertOk()->json('data.added'));
        $as('Doctor')->get("/api/v1/imaging-files/{$file}")->assertOk();

        Carbon::setTestNow(now()->addDays(3));
        $d = $this->load()->assertOk()->json('data');
        $this->assertSame([[], 5], [$d['not_loaded'], $d['added']['imaging requests']]);
        $this->assertSame($steps, $counts(), 'What was open has been reported, and a new day has begun.');
        $this->assertSame(7, DB::table('imaging_requests')->where('organization_id', $org->id)->where('status', 'reported')->count());
    }

    public function test_the_emergency_department_has_somebody_at_every_step_and_a_later_day_starts_again(): void
    {
        $this->load()->assertOk()->assertJsonPath('data.not_loaded', []);
        $org = app(DemoHospital::class)->find();
        $doctor = User::query()->where('email', 'demo.doctor@salora-demo.example.test')->firstOrFail();
        $board = fn (string $query = '') => $this->actingAsMember($doctor, $org)->getJson('/api/v1/emergency/board'.$query)->assertOk()->json('data');
        $here = $board();
        $this->assertSame([['waiting_triage', null], ['waiting', 'red'], ['in_treatment', 'orange'], ['in_treatment', 'yellow'], ['waiting', 'green']], array_map(fn ($v) => [$v['status'], $v['triage_category']], $here));
        $this->assertSame([null, true], [$here[2]['patient'], $here[2]['mine']], 'Nobody knows yet who this is.');
        $this->assertStringContainsString('(invented)', $here[2]['temp_label']);
        $this->assertSame(['discharged', 'lwbs'], collect($board('?state=closed'))->pluck('status')->sort()->values()->all());

        $resus = $this->actingAsMember($doctor, $org)->getJson("/api/v1/emergency/visits/{$here[2]['id']}/resuscitations")->assertOk()->json('data.0');
        $this->assertSame(['rosc', 7], [$resus['outcome'], count($resus['events'])]);
        $treated = $this->actingAsMember($doctor, $org)->getJson("/api/v1/emergency/visits/{$here[3]['id']}")->json('data');
        $this->assertSame(['orange', 'yellow'], array_column($treated['assessments'], 'category'));
        $this->actingAsMember($doctor, $org)->getJson("/api/v1/encounters/{$treated['encounter_id']}")->assertOk()->assertJsonCount(2, 'data.vital_signs')->assertJsonCount(1, 'data.notes');

        $this->travel(1)->days();
        $this->load()->assertOk()->assertJsonPath('data.not_loaded', [])->assertJsonPath('data.added.emergency visits', 7);
        $this->assertCount(5, $board());
        $this->assertNotContains($here[2]['id'], array_column($board(), 'id'));
    }

    public function test_the_theatre_has_an_operation_at_every_step_and_an_older_demo_gets_it_too(): void
    {
        // As it was: no theatre, and nobody who operates.
        $old = $this->mock(DemoTheatre::class);
        $old->shouldReceive('at')->once();
        $old->shouldReceive('load')->once();
        $this->load()->assertOk();
        $this->app->offsetUnset(DemoTheatre::class);
        $org = app(DemoHospital::class)->find();
        $this->assertSame(0, DB::table('theatres')->count());

        $d = $this->load()->assertOk()->json('data');
        $this->assertSame([[], ['patients' => 8, 'operations' => 9]], [$d['not_loaded'], $d['added']]);
        $as = fn (string $role) => $this->actingAsMember(User::query()->where('email', DemoHospital::email($role))->firstOrFail(), $org);
        $board = fn (string $query = '') => $as('Nurse')->getJson("/api/v1/theatre/board{$query}")->assertOk()->json('data');
        $steps = fn () => DB::table('surgical_cases as c')->join('patients as p', 'p.id', '=', 'c.patient_id')->orderBy('c.scheduled_start')->pluck('c.id', 'p.last_name')
            ->map(fn ($id) => $as('Nurse')->getJson("/api/v1/surgical-cases/{$id}")->assertOk()->json('data'));

        $today = $steps();
        $this->assertSame(['Demowell' => 'left_recovery', 'Trialgood' => 'in_recovery', 'Testfield' => 'sign_out', 'Sampleman' => 'sign_in', 'Placewell' => 'consent', 'Mocklane' => 'cancelled', 'Fictionwell' => 'consent', 'Exampledale' => 'consent', 'Samplecase' => 'consent'],
            $today->map(fn ($c) => $c['step'])->all());
        $this->assertSame(['Demo Surgeon', 'Demo Nurse Anaesthetist', 'home', 1, 2], [$today['Demowell']['surgeon_name'], $today['Demowell']['anaesthetist_name'], $today['Demowell']['recovery']['discharged_to'], $today['Demowell']['implants'], $today['Demowell']['supplies']]);
        $this->assertSame('DEMO General Ward', $today['Samplecase']['stay']['ward'], 'Fetched from a bed.');
        $sleeping = $as('Surgeon')->getJson("/api/v1/surgical-cases/{$today['Testfield']['id']}/anaesthesia")->assertOk()->json('data');
        $this->assertNull($sleeping['finalized_at']);
        $this->assertGreaterThan(9, count($sleeping['events']));
        $this->assertSame(0, DB::table('anaesthesia_events')->where('occurred_at', '>', now())->count(), 'Nothing is written down before it happens.');
        $this->assertSame([6, 8], array_column($as('Nurse')->getJson("/api/v1/surgical-cases/{$today['Trialgood']['id']}/recovery")->json('data.observations'), 'aldrete_score'));
        $as('Nurse')->getJson('/api/v1/implants?lot='.DB::table('case_implants')->value('lot_number'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.patient.name', 'Bola Demowell');
        $this->assertSame([[], []], [$this->load()->json('data.added'), $this->load()->json('data.not_loaded')], 'Nothing twice on one day.');

        // Three days later the old day is finished, what was planned has been done, and the theatre is as busy as before.
        $before = $today->map(fn ($c) => $c['id'])->all();
        $this->travel(3)->days();
        $this->assertSame([], $this->load()->assertOk()->json('data.not_loaded'));
        $this->assertSame([], $board()['earlier']);
        $this->assertEqualsCanonicalizing(['completed' => 8, 'cancelled' => 1], DB::table('surgical_cases')->whereIn('id', $before)->pluck('status')->countBy()->all());
        $this->assertSame($today->map(fn ($c) => $c['step'])->sort()->values()->all(), $steps()->map(fn ($c) => $c['step'])->sort()->values()->all());
        $this->assertSame(0, DB::table('recovery_records')->whereIn('case_id', $before)->whereNull('discharged_at')->count());
    }

    public function test_a_demo_made_before_the_stock_pages_gets_its_stores_and_its_inventory_manager(): void
    {
        // As it was: a dispensary with medicines, nothing else in the stores, and nobody who looks after them.
        $this->mock(DemoStock::class)->shouldReceive('load')->once();
        $this->load()->assertOk();
        $this->app->offsetUnset(DemoStock::class);
        $org = app(DemoHospital::class)->find();
        $this->assertSame(['DEMO Dispensary', 'DEMO Theatre shelf'], DB::table('stock_locations')->orderBy('name')->pluck('name')->all());
        $keeper = User::query()->where('email', DemoHospital::email('Inventory Manager'))->firstOrFail();
        DB::table('user_facilities')->whereIn('membership_id', DB::table('organization_memberships')->where('user_id', $keeper->id)->select('id'))->delete();
        DB::table('organization_memberships')->where('user_id', $keeper->id)->delete();
        DB::table('users')->where('id', $keeper->id)->delete();

        $d = $this->load()->assertOk()->json('data');
        $this->assertSame([[], ['requests for supplies' => 3, 'orders to suppliers' => 3]], [$d['not_loaded'], $d['added']]);
        $this->assertContains('demo.inventory-manager@salora-demo.example.test', array_column($d['accounts'], 'email'));
        $this->assertSame(4, DB::table('stock_locations')->where('organization_id', $org->id)->count());
    }

    public function test_a_demo_made_before_a_ward_existed_gets_it_in_the_same_hospital(): void
    {
        $this->load()->assertOk();
        $org = app(DemoHospital::class)->find()->id;
        // How a demo from an earlier version looks: no maternity ward, and no price on the general one.
        DB::table('wards')->where('name', 'DEMO Maternity Ward')->update(['name' => 'Another ward']);
        DB::table('wards')->where('name', 'DEMO General Ward')->update(['daily_rate_minor' => null]);
        Carbon::setTestNow(now()->addDay());

        $d = $this->load()->assertOk()->json('data');
        $this->assertFalse($d['created']);
        $this->assertSame([], $d['not_loaded']);
        $this->assertSame($org, app(DemoHospital::class)->find()->id, 'The demo that is there is filled; no second one is made.');
        $new = DB::table('wards')->where('organization_id', $org)->where('name', 'DEMO Maternity Ward')->first();
        $this->assertSame(4, DB::table('beds')->where('ward_id', $new->id)->count());
        $this->assertSame(1, DB::table('admissions')->where('ward_id', $new->id)->where('status', 'admitted')->count());
        $this->assertEquals([1500000, 2000000], DB::table('wards')->whereIn('name', ['DEMO General Ward', 'DEMO Maternity Ward'])->orderBy('name')->pluck('daily_rate_minor')->all());
    }

    public function test_a_ward_a_visitor_closed_stays_closed_and_the_others_are_still_filled(): void
    {
        $this->load()->assertOk();
        $ward = fn (string $name) => DB::table('wards')->where('name', $name)->value('id');
        Carbon::setTestNow(now()->addDay());
        DB::table('wards')->where('id', $ward('DEMO Maternity Ward'))->update(['is_active' => false]);

        $this->assertSame([], $this->load()->assertOk()->json('data.not_loaded'));
        $here = DB::table('admissions')->where('status', 'admitted')->pluck('ward_id')->countBy();
        $this->assertSame([1, 2, 0], [$here[$ward('DEMO General Ward')] ?? 0, $here[$ward('DEMO Children\'s Ward')] ?? 0, $here[$ward('DEMO Maternity Ward')] ?? 0]);
        $this->assertSame(0, (int) DB::table('wards')->where('id', $ward('DEMO Maternity Ward'))->value('is_active'));
    }

    public function test_a_new_password_signs_everyone_out_of_the_demo_and_nobody_else(): void
    {
        $old = $this->load()->json('data.password');
        $nurse = User::query()->where('email', 'demo.nurse@salora-demo.example.test')->firstOrFail();
        $nurse->createToken('tablet');
        $other = $this->makeUser();
        $other->createToken('tablet');

        $new = $this->load(['new_password' => true])->assertOk()->json('data.password');
        $this->assertNotSame($old, $new);
        $this->assertSame(0, $nurse->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
        $this->postJson('/api/v1/auth/login', ['email' => $nurse->email, 'password' => $old, 'device_name' => 'demo'])->assertStatus(401);
        $this->postJson('/api/v1/auth/login', ['email' => $nurse->email, 'password' => $new, 'device_name' => 'demo'])->assertOk();
        $this->postJson('/api/v1/patient/login', ['email' => DemoHospital::PATIENT_EMAIL, 'password' => $new, 'device_name' => 'demo'])->assertOk();
    }

    public function test_another_hospital_is_never_touched_even_when_it_looks_like_the_demo(): void
    {
        $real = $this->makeOrg('DEMO Street Hospital', 'starter');       // a customer whose name happens to start like that
        $facility = $this->makeFacility($real, 'DEMO1');
        $this->makePatient($real, $facility, ['first_name' => 'Bolaji', 'last_name' => 'Testperson']);
        $tables = ['patients', 'encounters', 'appointments', 'facilities', 'invoices', 'lab_requests', 'beds', 'organization_memberships'];
        $mine = fn () => array_map(fn ($t) => DB::table($t)->where('organization_id', $real->id)->count(), $tables);
        $before = $mine();

        $d = $this->load()->assertOk()->json('data');
        $this->assertTrue($d['created']);
        $this->assertNotSame($real->id, $d['organization']['id']);
        $this->assertSame($before, $mine());
        $this->assertNull($real->fresh()->demo_expires_at);

        // Without the demo flag the hospital is not recognised, and then nothing at all is written.
        Organization::query()->whereKey($d['organization']['id'])->update(['demo_expires_at' => null]);
        $rows = $this->rows();
        $this->load()->assertStatus(409)->assertJsonPath('error.code', 'demo_not_recognised');
        $this->assertSame($rows, $this->rows());
    }

    public function test_on_a_production_server_it_refreshes_a_demo_but_never_creates_one(): void
    {
        $admin = $this->platformUser('platform_admin');
        $this->app->detectEnvironment(fn () => 'production');
        $this->actingAsMember($admin)->postJson('/api/v1/platform/demo/load')->assertStatus(422)->assertJsonPath('error.code', 'demo_not_created');
        $this->assertSame(0, Organization::query()->count());

        Artisan::call('salora:seed-demo', ['--allow-production' => true]);
        $this->actingAsMember($admin)->postJson('/api/v1/platform/demo/load')->assertOk()->assertJsonPath('data.created', false)->assertJsonPath('data.password', null);
    }

    public function test_only_a_platform_operator_who_manages_organizations_may_load_it(): void
    {
        $this->postJson('/api/v1/platform/demo/load')->assertStatus(401);
        $org = $this->makeOrg();
        $this->actingAsMember($this->member($org, 'Organization Owner'), $org)->postJson('/api/v1/platform/demo/load')->assertStatus(403);
        $weaker = collect(config('salora.platform_roles'))->search(fn ($permissions) => ! array_intersect(['*', 'platform.organizations.manage'], $permissions));
        $this->assertIsString($weaker);
        $this->actingAsMember($this->platformUser($weaker))->postJson('/api/v1/platform/demo/load')->assertStatus(403);
        $this->assertSame(0, DB::table('users')->where('email', 'like', '%@salora-demo.example.test')->count());
    }

    public function test_a_part_a_visitor_broke_is_named_and_the_rest_is_still_loaded(): void
    {
        $this->load()->assertOk();
        DB::table('lab_tests')->where('code', 'FBC')->update(['is_active' => false]);
        Carbon::setTestNow(now()->addDay());

        $d = $this->load()->assertOk()->json('data');
        $this->assertSame(['Laboratory'], array_column($d['not_loaded'], 'part'));
        $this->assertStringContainsString('inactive', $d['not_loaded'][0]['reason']);
        $this->assertSame(8, $d['added']['visits'], 'Four in the clinic, two people who came into a bed, and two in the emergency department.');
        $this->assertArrayNotHasKey('laboratory requests', $d['added'], 'Half a laboratory day is not left behind.');
    }

    public function test_two_people_pressing_at_once_load_it_once(): void
    {
        $lock = Cache::lock('salora-demo-load', 60);
        $this->assertTrue($lock->get());
        $this->load()->assertStatus(409)->assertJsonPath('error.code', 'already_loading');
        $this->assertSame(0, Organization::query()->count());
        $lock->release();
    }

    public function test_the_command_refreshes_the_demo_that_is_there(): void
    {
        $this->assertSame(1, Artisan::call('salora:seed-demo', ['--refresh' => true]), 'Nothing to refresh yet.');
        $this->assertSame(0, Artisan::call('salora:seed-demo'));
        Carbon::setTestNow(now()->addDay());
        $this->assertSame(0, Artisan::call('salora:seed-demo', ['--refresh' => true]));
        $out = Artisan::output();
        $this->assertStringContainsString('8 visits', $out);
        $this->assertStringContainsString('keep the password they have', $out);
        $this->assertStringNotContainsString('Not loaded', $out);
    }
}
