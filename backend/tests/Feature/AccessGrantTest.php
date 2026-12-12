<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\AccessGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class AccessGrantTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    private const REASON = 'Unresponsive patient in casualty, need the prior history urgently.';

    public function test_break_glass_requires_a_real_justification(): void
    {
        $org = $this->makeOrg();
        $doctor = $this->member($org, 'Doctor');

        $this->actingAsMember($doctor, $org)->postJson('/api/v1/break-glass', ['justification' => 'urgent', 'scope' => 'patient', 'scope_id' => '01HX'])->assertStatus(422);
    }

    public function test_break_glass_is_time_limited_audited_and_retrospectively_reviewable(): void
    {
        $org = $this->makeOrg();
        $doctor = $this->member($org, 'Doctor');
        $director = $this->member($org, 'Medical Director');

        $payload = ['justification' => self::REASON, 'scope' => 'patient', 'scope_id' => '01HXPATIENT00000000000000'];
        $this->actingAsMember($doctor, $org)->postJson('/api/v1/break-glass', $payload + ['hours' => 99])->assertStatus(422);

        $id = $this->actingAsMember($doctor, $org)->postJson('/api/v1/break-glass', $payload + ['hours' => 2])->assertCreated()->json('data.id');

        $grant = $this->inTenant($org, fn () => AccessGrant::query()->find($id));
        $this->assertTrue($grant->isActive());
        $this->assertLessThanOrEqual(now()->addHours(2)->addMinute()->timestamp, $grant->expires_at->timestamp);

        $log = AuditLog::query()->where('action', 'access.break_glass.invoked')->first();
        $this->assertSame(self::REASON, $log->justification);
        $this->assertSame($doctor->id, $log->actor_user_id);

        // The invoker cannot review their own break-glass; a director can.
        $this->actingAsMember($doctor, $org)->postJson("/api/v1/access-grants/{$id}/review")->assertForbidden();
        $this->actingAsMember($director, $org)->postJson("/api/v1/access-grants/{$id}/review")->assertOk();
        $this->assertNotNull($this->inTenant($org, fn () => AccessGrant::query()->find($id)->reviewed_at));

        $this->travel(3)->hours();
        $this->assertFalse($this->inTenant($org, fn () => AccessGrant::query()->find($id)->isActive()), 'Grants must expire.');
    }

    public function test_roles_without_break_glass_permission_are_refused(): void
    {
        $org = $this->makeOrg();
        $reception = $this->member($org, 'Receptionist');

        $this->actingAsMember($reception, $org)->postJson('/api/v1/break-glass', [
            'justification' => self::REASON, 'scope' => 'patient', 'scope_id' => '01HX',
        ])->assertForbidden();
    }

    public function test_support_access_requires_organization_approval_and_is_time_limited(): void
    {
        $org = $this->makeOrg();
        $admin = $this->member($org, 'Hospital Administrator');
        $support = $this->platformUser('support_admin');

        $this->actingAsMember($support)->postJson("/api/v1/platform/organizations/{$org->id}/access-requests", [
            'justification' => 'Investigating ticket #4411 about failed invoice export.', 'hours' => 99,
        ])->assertStatus(422);

        $id = $this->actingAsMember($support)->postJson("/api/v1/platform/organizations/{$org->id}/access-requests", [
            'justification' => 'Investigating ticket #4411 about failed invoice export.', 'hours' => 4,
        ])->assertCreated()->json('data.id');

        $grant = $this->inTenant($org, fn () => AccessGrant::query()->find($id));
        $this->assertFalse($grant->isActive(), 'An unapproved support grant must not give access.');

        $this->actingAsMember($admin, $org)->postJson("/api/v1/access-grants/{$id}/approve")->assertOk();
        $this->assertTrue($this->inTenant($org, fn () => AccessGrant::query()->find($id)->isActive()));

        $this->actingAsMember($admin, $org)->postJson("/api/v1/access-grants/{$id}/revoke")->assertOk();
        $this->assertFalse($this->inTenant($org, fn () => AccessGrant::query()->find($id)->isActive()));
    }

    public function test_another_organizations_admin_cannot_approve_a_grant(): void
    {
        $a = $this->makeOrg('Org A');
        $b = $this->makeOrg('Org B');
        $support = $this->platformUser('support_admin');
        $id = $this->actingAsMember($support)->postJson("/api/v1/platform/organizations/{$a->id}/access-requests", [
            'justification' => 'Investigating ticket #4411 about failed invoice export.', 'hours' => 2,
        ])->json('data.id');

        $adminB = $this->member($b, 'Hospital Administrator');
        $this->actingAsMember($adminB, $b)->postJson("/api/v1/access-grants/{$id}/approve")->assertNotFound();
    }
}
