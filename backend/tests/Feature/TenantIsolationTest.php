<?php

namespace Tests\Feature;

use App\Modules\Facilities\Models\Facility;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** A hospital must never see or change another hospital's records. */
class TenantIsolationTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    public function test_listing_returns_only_own_facilities(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $this->makeFacility($a, 'A1');
        $this->makeFacility($b, 'B1');

        $admin = $this->member($a, 'Hospital Administrator');
        $codes = collect($this->actingAsMember($admin, $a)->getJson('/api/v1/facilities')->assertOk()->json('data'))->pluck('code');

        $this->assertEquals(['A1'], $codes->all());
    }

    public function test_other_tenants_facility_looks_nonexistent(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $foreign = $this->makeFacility($b, 'B1');
        $admin = $this->member($a, 'Hospital Administrator');

        $this->actingAsMember($admin, $a)->getJson("/api/v1/facilities/{$foreign->id}")->assertNotFound();
        $this->actingAsMember($admin, $a)->patchJson("/api/v1/facilities/{$foreign->id}", ['name' => 'Hacked'])->assertNotFound();

        $this->assertSame('Facility B1', app(TenantContext::class)->withoutTenancy(fn () => Facility::query()->find($foreign->id)->name));
    }

    public function test_client_supplied_organization_id_is_ignored_on_create(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $admin = $this->member($a, 'Hospital Administrator');

        $id = $this->actingAsMember($admin, $a)->postJson('/api/v1/facilities', [
            'name' => 'New', 'code' => 'NEW1', 'organization_id' => $b->id,
        ])->assertCreated()->json('data.id');

        $this->assertSame($a->id, app(TenantContext::class)->withoutTenancy(fn () => Facility::query()->find($id)->organization_id));
    }

    public function test_cannot_select_an_organization_the_user_is_not_a_member_of(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $admin = $this->member($a, 'Hospital Administrator');

        $this->actingAsMember($admin, $b)->getJson('/api/v1/facilities')->assertForbidden();
    }

    public function test_scoped_models_fail_closed_without_a_tenant(): void
    {
        $a = $this->makeOrg('Org A');
        $this->makeFacility($a, 'A1');

        $this->assertSame(0, Facility::query()->count(), 'No tenant context must mean no rows.');
        $this->assertSame(1, app(TenantContext::class)->withoutTenancy(fn () => Facility::query()->count()));
    }

    public function test_department_cannot_be_attached_to_another_tenants_facility(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $foreign = $this->makeFacility($b, 'B1');
        $admin = $this->member($a, 'Hospital Administrator');

        $this->actingAsMember($admin, $a)->postJson('/api/v1/departments', [
            'facility_id' => $foreign->id, 'name' => 'Sneaky', 'code' => 'SNK',
        ])->assertStatus(422);
    }

    public function test_database_rejects_cross_tenant_department_even_if_the_app_layer_is_bypassed(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $foreign = $this->makeFacility($b, 'B1');

        $this->expectException(QueryException::class);
        DB::table('departments')->insert([
            'id' => (string) Str::ulid(), 'organization_id' => $a->id, 'facility_id' => $foreign->id,
            'name' => 'X', 'code' => 'X', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_user_and_role_listings_are_tenant_scoped(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $this->member($b, 'Doctor');
        $adminA = $this->member($a, 'Hospital Administrator');

        $users = $this->actingAsMember($adminA, $a)->getJson('/api/v1/users')->assertOk()->json('data');
        // Org A has its owner + the administrator; none of B's people.
        $this->assertCount(2, $users);
        $this->assertStringNotContainsString('Org B', json_encode($users));

        $roles = $this->actingAsMember($adminA, $a)->getJson('/api/v1/roles')->assertOk()->json('data');
        $this->assertCount(count(config('salora.role_templates')), $roles);
    }

    public function test_audit_log_endpoint_shows_only_own_organization(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $this->makeFacility($a, 'A1');
        $foreign = $this->makeFacility($b, 'B1');
        $owner = $this->member($a, 'Organization Owner');

        $logs = $this->actingAsMember($owner, $a)->getJson('/api/v1/audit-logs')->assertOk()->json('data');

        $this->assertNotEmpty($logs);
        // Compare real identifiers, not raw text: random ids can contain any short string by chance.
        $this->assertNotContains($foreign->id, array_column($logs, 'entity_id'));
        $this->assertStringNotContainsString($foreign->id, json_encode($logs));
        $this->assertStringNotContainsString('"code":"B1"', json_encode($logs));
    }

    public function test_suspended_organization_is_locked_out(): void
    {
        $a = $this->makeOrg('Org A');
        $admin = $this->member($a, 'Hospital Administrator');
        $a->status = 'suspended';
        $a->save();

        $this->actingAsMember($admin, $a)->getJson('/api/v1/facilities')->assertForbidden();
    }
}
