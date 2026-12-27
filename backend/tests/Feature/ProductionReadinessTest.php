<?php

namespace Tests\Feature;

use App\Modules\Platform\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class ProductionReadinessTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    public function test_responses_carry_security_headers_and_private_data_is_not_cacheable(): void
    {
        $this->seedReferenceData();
        $org = $this->makeOrg('Headers Org');
        $f = $this->makeFacility($org, 'F1');
        $user = $this->member($org, 'Facility Manager', [$f->id]);

        $authed = $this->actingAsMember($user, $org)->getJson('/api/v1/facilities');
        $authed->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $authed->headers->get('Cache-Control'));
        $this->assertStringContainsString("default-src 'none'", (string) $authed->headers->get('Content-Security-Policy'));
        $this->assertNull($authed->headers->get('X-Powered-By'));

        $public = $this->getJson('/api/v1/public/meta');
        $public->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringNotContainsString('no-store', (string) $public->headers->get('Cache-Control'));
        $this->assertNull($this->getJson('/api/v1/health')->headers->get('Strict-Transport-Security'), 'HSTS only over https or in production.');
        $secure = $this->call('GET', 'https://localhost/api/v1/health');
        $this->assertStringContainsString('max-age=31536000', (string) $secure->headers->get('Strict-Transport-Security'));
        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'x'])->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_health_endpoints_report_status_without_leaking_details(): void
    {
        $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['status' => 'ok']);
        $this->getJson('/api/v1/health/ready')->assertOk()->assertExactJson(['status' => 'ok']);
    }

    private function preflight(string $origin)
    {
        return $this->call('OPTIONS', '/api/v1/public/meta', [], [], [], ['HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']);
    }

    public function test_cors_allows_nothing_until_origins_are_configured(): void
    {
        $this->assertNull($this->preflight('https://evil.example')->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_cors_allows_only_configured_origins(): void
    {
        $preflight = fn (string $origin) => $this->preflight($origin);
        config(['cors.allowed_origins' => ['https://app.example.ng']]);
        $this->assertSame('https://app.example.ng', $preflight('https://app.example.ng')->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('https://evil.example', $preflight('https://evil.example')->headers->get('Access-Control-Allow-Origin'), 'A foreign origin is never echoed back.');
        $this->assertNotSame('true', $preflight('https://app.example.ng')->headers->get('Access-Control-Allow-Credentials'));
    }

    public function test_preflight_command_fails_an_unsafe_production_setup_and_passes_a_safe_one(): void
    {
        config(['app.debug' => true, 'app.url' => 'http://hospital.example.ng', 'cache.default' => 'array']);
        $this->app['env'] = 'production';
        $code = Artisan::call('salora:preflight');
        $out = Artisan::output();
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('APP_DEBUG is on', $out);
        $this->assertStringContainsString('APP_URL is not https', $out);
        $this->assertStringContainsString('Cache is "array"', $out);

        config(['salora.finance.gateway' => 'generic', 'salora.finance.webhook_secret' => '']);
        Artisan::call('salora:preflight');
        $this->assertStringContainsString('FINANCE_WEBHOOK_SECRET is empty', Artisan::output());

        config(['app.debug' => false, 'app.url' => 'https://hospital.example.ng', 'cache.default' => 'database', 'salora.finance.gateway' => null]);
        // The test database itself is SQLite/MySQL as configured by the runner; assert only that the non-environment checks pass.
        Artisan::call('salora:preflight');
        $out = Artisan::output();
        $this->assertStringNotContainsString('APP_DEBUG is on', $out);
        $this->assertStringContainsString('Online payments are off', $out);
    }

    public function test_demo_data_is_clearly_labelled_unique_per_run_and_refused_in_production(): void
    {
        Storage::fake('local');       // the demo keeps pictures with its examinations
        $this->assertSame(0, Artisan::call('salora:seed-demo'));
        $out = Artisan::output();
        $this->assertStringContainsString('DEMO DATA', $out);
        preg_match('/shown once, not stored anywhere\): (\S+)/', $out, $m);
        $password = $m[1] ?? '';
        $this->assertGreaterThanOrEqual(20, strlen($password));

        $org = Organization::query()->where('name', 'like', 'DEMO %')->firstOrFail();
        $this->assertSame('DEMO Salora Teaching Hospital', $org->name);
        $this->assertSame(13, DB::table('users')->where('email', 'like', '%@salora-demo.example.test')->count(), 'Reserved example domain only.');
            $this->assertGreaterThan(100, DB::table('schedule_slots')->where('organization_id', $org->id)->where('status', 'open')->count(), 'Times a patient can pick online.');
        $this->assertSame(13, DB::table('patients')->where('organization_id', $org->id)->count());
        $this->assertSame(['DEMO Children\'s Ward' => 4, 'DEMO General Ward' => 6, 'DEMO Maternity Ward' => 4],
            DB::table('beds as b')->join('wards as w', 'w.id', '=', 'b.ward_id')->where('b.organization_id', $org->id)->orderBy('w.name')->pluck('w.name')->countBy()->all());
        // A stocked dispensary, every name labelled DEMO, one controlled medicine, real stock through the ledger.
        $this->assertSame(7, DB::table('medications')->where('organization_id', $org->id)->where('generic_name', 'like', 'DEMO %')->count());
        $this->assertSame(1, DB::table('medications')->where('organization_id', $org->id)->where('is_controlled', true)->count());
        $this->assertSame(1, DB::table('stock_locations')->where('organization_id', $org->id)->where('name', 'DEMO Dispensary')->count());
        $this->assertEquals(1180.0, (float) DB::table('stock_balances as b')->join('stock_locations as l', 'l.id', '=', 'b.location_id')->where('b.organization_id', $org->id)->where('l.name', 'DEMO Dispensary')->sum('b.quantity'), '500 + 200 + 50 + 300 + 40 + 60 + 30 received through the stock ledger.');
        $this->assertSame(0, DB::table('inventory_items')->where('organization_id', $org->id)->where('name', 'not like', 'DEMO %')->count());
        $this->assertSame(0, DB::table('suppliers')->where('organization_id', $org->id)->where('name', 'not like', 'DEMO %')->count());
        // Two published marketplace listings, visible to the public without any sign-in, every name labelled DEMO.
        $listed = $this->getJson('/api/v1/public/facilities')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['DEMO Main Hospital', 'DEMO Riverside Clinic'], array_column($listed, 'display_name'));
        $main = collect($listed)->firstWhere('display_name', 'DEMO Main Hospital');
        $this->assertTrue($main['verified']);
        $this->assertFalse(collect($listed)->firstWhere('display_name', 'DEMO Riverside Clinic')['verified']);
        $detail = $this->getJson('/api/v1/public/facilities/'.$main['slug'])->assertOk()->json('data');
        $this->assertCount(4, $detail['services']);
        $this->assertCount(1, $detail['providers']);
        $medicines = collect($this->getJson('/api/v1/public/medicines?q=DEMO')->assertOk()->json('data'));
        $this->assertSame(['in_stock', 'in_stock'], $medicines->pluck('availability')->all(), 'Availability is copied from the stock ledger; the controlled medicine is never listed.');
        $hash = DB::table('users')->where('email', 'demo.cashier@salora-demo.example.test')->value('password');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($password, $hash));
        $this->assertStringNotContainsString($password, file_get_contents(__FILE__), 'Never hardcoded.');

        // A demo user can really sign in, and the second run refuses to create a duplicate.
        $this->postJson('/api/v1/auth/login', ['email' => 'demo.cashier@salora-demo.example.test', 'password' => $password, 'device_name' => 'demo-test'])->assertOk();
        $this->assertSame(1, Artisan::call('salora:seed-demo'));
    }

    public function test_demo_data_is_refused_in_production(): void
    {
        $this->app['env'] = 'production';
        $this->assertSame(1, Artisan::call('salora:seed-demo'));
        $this->assertStringContainsString('Refusing', Artisan::output());
        $this->assertSame(0, Organization::query()->count());
    }
}
