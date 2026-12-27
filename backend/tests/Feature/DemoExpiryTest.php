<?php

namespace Tests\Feature;

use App\Modules\Platform\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** A demo organization lasts 72 hours, is then suspended (not deleted), and a platform operator can extend it; any organization can be suspended and reactivated. */
class DemoExpiryTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');       // the demo keeps pictures with its examinations
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seedReferenceData();
    }

    private function admin()
    {
        return $this->actingAsMember($this->platformUser('platform_admin'));
    }

    public function test_seeding_a_demo_sets_a_72_hour_expiry(): void
    {
        Artisan::call('salora:seed-demo', ['--allow-production' => true]);
        $demo = Organization::query()->where('name', 'like', 'DEMO %')->firstOrFail();

        $this->assertTrue($demo->isDemo());
        $this->assertEqualsWithDelta(72 * 3600, now()->diffInSeconds($demo->demo_expires_at, false), 120);
    }

    public function test_an_expired_demo_is_suspended_and_can_be_extended_but_not_simply_reactivated(): void
    {
        $org = $this->makeOrg('DEMO Hospital', 'starter');
        $org->demo_expires_at = now()->addHours(72);
        $org->status = 'verified';
        $org->save();

        // not yet due: the hourly job leaves it alone
        Artisan::call('platform:expire-demos');
        $this->assertSame('verified', $org->fresh()->status);

        Carbon::setTestNow(now()->addHours(73));
        Artisan::call('platform:expire-demos');
        $this->assertSame('suspended', $org->fresh()->status);

        // a plain reactivation is refused while the demo is expired, so the next hourly run would not just undo it
        $this->admin()->patchJson("/api/v1/platform/organizations/{$org->id}/status", ['status' => 'verified'])->assertStatus(422)->assertJsonPath('error.code', 'demo_expired');

        // extending gives a fresh 72 hours and reactivates it
        $this->admin()->postJson("/api/v1/platform/organizations/{$org->id}/demo/extend")->assertOk();
        $fresh = $org->fresh();
        $this->assertSame('verified', $fresh->status);
        $this->assertEqualsWithDelta(72 * 3600, now()->diffInSeconds($fresh->demo_expires_at, false), 120);
        Artisan::call('platform:expire-demos');
        $this->assertSame('verified', $org->fresh()->status);

        Carbon::setTestNow();
    }

    public function test_extend_only_applies_to_demos_and_a_suspended_organization_cannot_be_operated(): void
    {
        $org = $this->makeOrg('Real Hospital', 'starter');
        $this->makeFacility($org, 'F1');
        $owner = $this->member($org, 'Organization Owner');

        $this->admin()->postJson("/api/v1/platform/organizations/{$org->id}/demo/extend")->assertStatus(422)->assertJsonPath('error.code', 'not_a_demo');

        $this->actingAsMember($owner, $org)->getJson('/api/v1/facilities')->assertOk();
        $this->admin()->patchJson("/api/v1/platform/organizations/{$org->id}/status", ['status' => 'suspended'])->assertOk();
        $this->actingAsMember($owner, $org)->getJson('/api/v1/facilities')->assertStatus(403);
        $this->admin()->patchJson("/api/v1/platform/organizations/{$org->id}/status", ['status' => 'verified'])->assertOk();
        $this->actingAsMember($owner, $org)->getJson('/api/v1/facilities')->assertOk();
    }
}
