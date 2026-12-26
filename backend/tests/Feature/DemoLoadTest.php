<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Laboratory\Models\LabRequest;
use App\Modules\Platform\Demo\DemoHospital;
use App\Modules\Platform\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** "Load demo data" in the administration portal: one demo hospital with work in every department, a new day each time it is loaded on a new day, and no other hospital touched. */
class DemoLoadTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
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
            'visits' => $n('encounters', 'open'), 'in a bed' => $n('admissions', 'admitted'), 'free beds' => $n('beds', 'available'), 'emergency' => $n('ed_visits', 'waiting') + $n('ed_visits', 'waiting_triage'),
            'dangerous results' => $n('critical_result_alerts', 'open'), 'asked for a time' => $n('appointments', 'requested'), 'booked' => DB::table('appointments')->where('organization_id', $org->id)->where('status', 'confirmed')->where('starts_at', '>', now())->count(),
            'laboratory' => $this->inTenant($org, fn () => array_combine(LabRequest::STEPS, array_map(fn ($s) => LabRequest::query()->needing($s)->count(), LabRequest::STEPS)))];
    }

    public function test_the_first_load_creates_a_hospital_with_work_in_every_department(): void
    {
        $d = $this->load()->assertOk()->json('data');
        $this->assertTrue($d['created']);
        $this->assertSame([], $d['not_loaded']);
        $this->assertSame(['patients' => 13, 'visits' => 5, 'laboratory requests' => 7, 'appointments' => 13, 'bills' => 6], $d['added']);
        $this->assertSame('DEMO Salora Teaching Hospital', $d['organization']['name']);
        $this->assertSame('0', ini_get('max_execution_time'), 'A process without a time limit is not given one.');
        $this->assertCount(11, $d['accounts']);
        $this->assertGreaterThanOrEqual(20, strlen($d['password']));

        $this->assertEquals(['waiting' => 5, 'visits' => 4, 'in a bed' => 2, 'free beds' => 2, 'emergency' => 3, 'dangerous results' => 2, 'asked for a time' => 6, 'booked' => 2,
            'laboratory' => ['collect' => 1, 'receive' => 1, 'enter' => 3, 'verify' => 2]], $this->open());
        $this->assertSame(['bank_transfer', 'card_pos', 'cash'], DB::table('payments')->orderBy('method')->pluck('method')->all());
        $this->assertSame(1, DB::table('invoices')->where('status', 'draft')->count());
        $this->assertSame(2, DB::table('prescriptions')->where('status', 'verified')->count());
        $this->assertSame(2, DB::table('patient_allergies')->count());
        $this->assertSame(1, DB::table('referrals')->where('status', 'issued')->count());

        // Nobody verified their own result, and nothing came from outside the ordinary rules.
        $this->assertSame(0, DB::table('lab_result_verifications as v')->join('lab_results as r', 'r.request_item_id', '=', 'v.request_item_id')->whereColumn('r.entered_by', 'v.verified_by')->count());
        $this->assertSame(0, Artisan::call('audit:verify'), 'Both audit trails are whole.');

        // The hospital's trail names the demo staff; the platform's names who pressed the button. The password is on neither.
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'platform.organization.demo_loaded')->whereNull('organization_id')->whereNotNull('actor_user_id')->count());
        $this->assertSame(0, DB::table('audit_logs')->where('changes', 'like', '%'.$d['password'].'%')->count());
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
        $this->assertSame([], array_diff_assoc($this->rows(), $before));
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
        $this->assertSame(['visits' => 4, 'laboratory requests' => 6, 'appointments' => 13, 'bills' => 2], $d['added']);
        $this->assertEquals($day, $this->open(), 'Every department looks as full as on the first day, and nothing of the old day is left open.');
        $this->assertSame(13, DB::table('patients')->count(), 'The same people come back.');
        $this->assertSame('verified', $org->fresh()->status);
        $this->assertEqualsWithDelta(72 * 3600, now()->diffInSeconds($org->fresh()->demo_expires_at, false), 60);
        $this->assertSame(0, DB::table('encounters')->where('status', 'open')->where('started_at', '<', now()->startOfDay())->count());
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
        $this->assertSame(4, $d['added']['visits']);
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
        $this->assertStringContainsString('4 visits', $out);
        $this->assertStringContainsString('keep the password they have', $out);
        $this->assertStringNotContainsString('Not loaded', $out);
    }
}
