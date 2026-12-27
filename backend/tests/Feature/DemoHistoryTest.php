<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Platform\Demo\DemoHospital;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** The weeks before today in the demo hospital: what the reports show, and that a later load adds only the days since the last one. */
class DemoHistoryTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seedReferenceData();
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:00:00'));       // a Wednesday morning
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function load(int $days, float $seconds = 600): array
    {
        config(['salora.demo.history_days' => $days, 'salora.demo.history_seconds' => $seconds]);

        return $this->actingAsMember($this->platformUser('platform_admin'))->postJson('/api/v1/platform/demo/load')->assertOk()->json('data');
    }

    private function report(string $role, string $path): array
    {
        return $this->actingAsMember(User::query()->where('email', DemoHospital::email($role))->firstOrFail(), app(DemoHospital::class)->find())->getJson("/api/v1/{$path}")->assertOk()->json('data');
    }

    /** @return array<string, int> visits by the day they started, today left out */
    private function days(): array
    {
        return DB::table('encounters')->where('started_at', '<', now()->startOfDay()->subHour())->pluck('started_at')->countBy(fn ($at) => Carbon::parse($at)->setTimezone('Africa/Lagos')->toDateString())->sortKeys()->all();
    }

    public function test_the_weeks_before_today_fill_every_report_and_leave_nothing_open(): void
    {
        $d = $this->load(21);
        $this->assertSame([], $d['not_loaded']);
        $this->assertSame('2026-12-23 10:00:00', now()->toDateTimeString(), 'The clock is right again.');
        $this->assertCount(21, $this->days(), 'Somebody was seen on every day.');
        $this->assertGreaterThan(45, $d['added']['visits']);

        $span = '?from=2026-12-13&to=2026-12-22';
        $work = $this->report('Hospital Administrator', "reports/operations{$span}");
        $this->assertSame(0, collect($work['over_time'])->where('visits', 0)->count());
        foreach (['visits', 'appointments', 'admitted', 'emergency', 'operations'] as $n) {
            $this->assertGreaterThan(0, collect($work['over_time'])->sum($n), $n);
            $this->assertGreaterThan(0, $work['previous'][$n], "{$n} before");
        }
        $this->assertEqualsCanonicalizing(['completed', 'no_show', 'cancelled'], array_column($work['appointments_by_status'], 'status'), 'Nobody is still waiting from an earlier day.');
        $care = $this->report('Hospital Administrator', "reports/clinical{$span}");
        $this->assertGreaterThan(5, count($care['top_diagnoses']));
        $this->assertSame($care['laboratory']['tests_ordered'], $care['laboratory']['tests_verified']);
        $this->assertSame(['completed'], array_column($care['prescriptions_by_status'], 'status'));

        $money = $this->report('Accountant', "reports/finance{$span}");
        $this->assertEqualsCanonicalizing(['cash', 'bank_transfer', 'card_pos'], array_column($money['collected_by_method_minor'], 'method'));
        $this->assertEqualsCanonicalizing(['consultation', 'bed', 'lab', 'pharmacy'], array_column($money['revenue_by_category_minor'], 'category'));
        $this->assertGreaterThan($money['collected_minor'], $money['invoices']['invoiced_minor'], 'Some of it is still owed.');
        $this->assertGreaterThan(0, $money['pharmacy_counter_sales']['count']);
        $this->assertTrue($this->report('Organization Owner', 'finance/reconcile')['ok'], 'The books agree with the bills.');

        // Everything carries the time at which it would have happened, also what is written once and has no time of its own to give.
        foreach (['anaesthesia_events' => 'created_at', 'recovery_observations' => 'created_at', 'case_supplies' => 'created_at', 'payments' => 'received_at', 'journal_entries' => 'posted_at', 'dispensations' => 'created_at', 'appointment_history' => 'created_at', 'clinical_note_versions' => 'created_at', 'lab_sample_events' => 'created_at', 'prescription_verifications' => 'created_at', 'invoice_items' => 'created_at'] as $table => $at) {
            $this->assertSame(0, DB::table($table)->where($at, '>', now())->count(), "{$table} in the future");
            $this->assertGreaterThan(0, DB::table($table)->where($at, '<', now()->subDays(14))->count(), "{$table} weeks ago");
        }
        $theirs = DB::table('encounters')->where('started_at', '<', now()->subDay())->distinct()->pluck('patient_id');
        $this->assertSame(0, DB::table('encounters')->whereIn('patient_id', $theirs)->where('status', 'open')->count());
        $this->assertSame(0, DB::table('admissions')->whereIn('patient_id', $theirs)->where('status', 'admitted')->count());
        $this->assertSame(0, DB::table('ed_visits')->whereIn('patient_id', $theirs)->whereNull('closed_at')->count());
        $this->assertSame(0, DB::table('surgical_cases')->where('scheduled_start', '<', now()->startOfDay())->where('status', '<>', 'completed')->count());
        $this->assertSame(0, DB::table('recovery_records')->where('arrived_at', '<', now()->startOfDay())->whereNull('discharged_at')->count());
        $this->assertSame(0, DB::table('user_notifications')->where('created_at', '<', now()->subHours(12))->count(), 'Nobody finds weeks of old messages.');
    }

    public function test_a_later_load_adds_only_the_days_since_the_last_one(): void
    {
        $this->load(6);
        $before = $this->days();
        $this->assertSame(['2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22'], array_keys($before));
        $people = DB::table('patients')->count();

        $again = $this->load(6);
        $this->assertSame([[], []], [$again['added'], $again['not_loaded']], 'Nothing twice.');

        Carbon::setTestNow(Carbon::parse('2026-12-26 10:00:00'));
        $this->assertSame([], $this->load(6)['not_loaded']);
        $after = $this->days();
        $this->assertSame(['2026-12-23', '2026-12-24', '2026-12-25'], array_values(array_diff(array_keys($after), array_keys($before))));
        $this->assertSame($before, array_intersect_key($after, $before));
        $this->assertSame($people, DB::table('patients')->count());
    }

    public function test_a_slow_server_stops_in_time_and_the_next_load_goes_on(): void
    {
        $first = $this->load(3, 0);
        $this->assertSame([['part' => 'Earlier weeks', 'reason' => '2 of the days before today are still to come. Load the demo data again to add them.']], $first['not_loaded']);
        $this->assertSame(['2026-12-20'], array_keys($this->days()));

        $this->assertSame([], $this->load(3)['not_loaded']);
        $this->assertSame(['2026-12-20', '2026-12-21', '2026-12-22'], array_keys($this->days()));
    }
}
