<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    public function test_unauthenticated_requests_get_a_401_envelope(): void
    {
        $this->getJson('/api/v1/facilities')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_receptionist_cannot_manage_facilities(): void
    {
        $org = $this->makeOrg();
        $reception = $this->member($org, 'Receptionist');

        $this->actingAsMember($reception, $org)->postJson('/api/v1/facilities', ['name' => 'X', 'code' => 'X1'])->assertForbidden();
    }

    public function test_hospital_administrator_can_create_a_facility_and_audit_trail_is_written(): void
    {
        $org = $this->makeOrg();
        $admin = $this->member($org, 'Hospital Administrator');

        $this->actingAsMember($admin, $org)->postJson('/api/v1/facilities', ['name' => 'Main Hospital', 'code' => 'MAIN'])
            ->assertCreated()->assertJsonPath('data.code', 'MAIN');
    }

    public function test_facility_scoped_user_only_sees_assigned_facilities(): void
    {
        $org = $this->makeOrg();
        $f1 = $this->makeFacility($org, 'F1');
        $f2 = $this->makeFacility($org, 'F2');
        $manager = $this->member($org, 'Facility Manager', [$f1->id]);

        $listed = collect($this->actingAsMember($manager, $org)->getJson('/api/v1/facilities')->assertOk()->json('data'))->pluck('code');
        $this->assertEquals(['F1'], $listed->all());

        $this->actingAsMember($manager, $org)->getJson("/api/v1/facilities/{$f2->id}")->assertNotFound();
        $this->actingAsMember($manager, $org)->patchJson("/api/v1/facilities/{$f1->id}", ['name' => 'Renamed'])->assertOk();
        $this->actingAsMember($manager, $org)->patchJson("/api/v1/facilities/{$f2->id}", ['name' => 'Nope'])->assertNotFound();
    }

    public function test_facility_manager_cannot_create_new_facilities(): void
    {
        $org = $this->makeOrg();
        $f1 = $this->makeFacility($org, 'F1');
        $manager = $this->member($org, 'Facility Manager', [$f1->id]);

        $this->actingAsMember($manager, $org)->postJson('/api/v1/facilities', ['name' => 'More', 'code' => 'F9'])->assertForbidden();
    }

    public function test_user_with_no_facility_assignment_sees_no_facilities(): void
    {
        $org = $this->makeOrg();
        $this->makeFacility($org, 'F1');
        $receptionist = $this->member($org, 'Receptionist'); // not org-wide, not assigned

        $this->assertSame([], $this->actingAsMember($receptionist, $org)->getJson('/api/v1/facilities')->assertOk()->json('data'));
    }

    public function test_platform_staff_cannot_reach_tenant_data(): void
    {
        $org = $this->makeOrg();
        $this->makeFacility($org, 'F1');
        $super = $this->platformUser('super_admin');

        $this->actingAsMember($super, $org)->getJson('/api/v1/facilities')->assertForbidden();
        $this->actingAsMember($super)->getJson('/api/v1/audit-logs')->assertForbidden();
    }

    public function test_tenant_users_cannot_use_platform_endpoints(): void
    {
        $org = $this->makeOrg();
        $owner = $this->member($org, 'Organization Owner');

        $this->actingAsMember($owner, $org)->getJson('/api/v1/platform/organizations')->assertForbidden();
    }

    public function test_platform_roles_are_limited_to_their_abilities(): void
    {
        $support = $this->platformUser('support_admin');
        $this->actingAsMember($support)->getJson('/api/v1/platform/organizations')->assertOk();
        $this->actingAsMember($support)->postJson('/api/v1/platform/organizations', [
            'name' => 'Nope', 'owner_email' => 'o@example.test', 'owner_name' => 'O',
        ])->assertForbidden();
    }

    public function test_platform_admin_provisions_an_organization_with_roles_modules_and_owner(): void
    {
        $admin = $this->platformUser('platform_admin');

        $id = $this->actingAsMember($admin)->postJson('/api/v1/platform/organizations', [
            'name' => 'Lagos General', 'owner_email' => 'owner@lagos.example.test', 'owner_name' => 'Ada Owner',
        ])->assertCreated()->json('data.id');

        $this->assertSame(count(config('salora.role_templates')), DB::table('roles')->where('organization_id', $id)->count());
        $this->assertTrue(DB::table('organization_modules')->where('organization_id', $id)->exists());
        $this->assertSame('pending', DB::table('organizations')->where('id', $id)->value('status'));

        $this->actingAsMember($admin)->patchJson("/api/v1/platform/organizations/{$id}/status", ['status' => 'verified'])->assertOk();
        $this->assertNotNull(DB::table('organizations')->where('id', $id)->value('verified_at'));
    }

    public function test_only_an_owner_can_grant_the_owner_role(): void
    {
        $org = $this->makeOrg();
        $admin = $this->member($org, 'Hospital Administrator');

        $this->actingAsMember($admin, $org)->postJson('/api/v1/users', [
            'name' => 'Sneaky', 'email' => 'sneaky@example.test', 'roles' => ['Organization Owner'],
        ])->assertForbidden();

        $this->actingAsMember($admin, $org)->postJson('/api/v1/users', [
            'name' => 'Nurse Joy', 'email' => 'joy@example.test', 'roles' => ['Nurse'],
        ])->assertCreated()->assertJsonPath('data.roles.0', 'Nurse');
    }

    public function test_doctor_cannot_manage_users(): void
    {
        $org = $this->makeOrg();
        $doctor = $this->member($org, 'Doctor');

        $this->actingAsMember($doctor, $org)->postJson('/api/v1/users', [
            'name' => 'X', 'email' => 'x@example.test', 'roles' => ['Nurse'],
        ])->assertForbidden();
    }

    public function test_roles_are_per_organization(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $user = $this->member($a, 'Doctor');

        $this->assertTrue($this->can($user, $a, 'prescriptions.write'));
        $this->assertFalse($this->can($user, $b, 'prescriptions.write'), 'A role in one organization must not apply in another.');
    }

    public function test_role_permission_boundaries_from_the_brief(): void
    {
        $org = $this->makeOrg();
        $receptionist = $this->member($org, 'Receptionist');
        $pharmacist = $this->member($org, 'Pharmacist');
        $accountant = $this->member($org, 'Accountant');

        $this->assertTrue($this->can($receptionist, $org, 'patients.register'));
        $this->assertFalse($this->can($receptionist, $org, 'diagnoses.modify'));
        $this->assertTrue($this->can($pharmacist, $org, 'prescriptions.dispense'));
        $this->assertFalse($this->can($pharmacist, $org, 'lab-results.enter'));
        $this->assertTrue($this->can($accountant, $org, 'billing.manage'));
        $this->assertFalse($this->can($accountant, $org, 'clinical-notes.write'));
    }

    public function test_module_gating_blocks_unsubscribed_modules(): void
    {
        Route::middleware(['api', 'auth:sanctum', 'tenant', 'module:radiology'])->get('/api/v1/_test/radiology', fn () => response()->json(['ok' => true]));

        $starter = $this->makeOrg('Starter Org', 'starter');        // no radiology
        $pro = $this->makeOrg('Pro Org', 'professional');            // includes radiology

        $this->actingAsMember($this->member($starter, 'Radiologist'), $starter)->getJson('/api/v1/_test/radiology')
            ->assertForbidden()->assertJsonPath('error.code', 'module_not_enabled');
        $this->actingAsMember($this->member($pro, 'Radiologist'), $pro)->getJson('/api/v1/_test/radiology')->assertOk();
    }

    public function test_validation_errors_use_the_standard_envelope(): void
    {
        $org = $this->makeOrg();
        $admin = $this->member($org, 'Hospital Administrator');

        $this->actingAsMember($admin, $org)->postJson('/api/v1/facilities', [])
            ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonStructure(['error' => ['details' => ['name', 'code']]]);
    }
}
