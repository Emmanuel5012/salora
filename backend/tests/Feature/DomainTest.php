<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Platform\Domains\CertificateChecker;
use App\Modules\Platform\Domains\DnsResolver;
use App\Modules\Platform\Domains\DomainException;
use App\Modules\Platform\Domains\DomainRegistry;
use App\Modules\Platform\Domains\HostDirectory;
use App\Modules\Platform\Domains\Hostname;
use App\Modules\Platform\Models\TenantDomain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeCertificateChecker;
use Tests\Support\FakeDnsResolver;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Delivery phase 1: domain registry, verification, activation, host routing, edge eligibility. Test ids refer to documentation/TESTING_STRATEGY.md. */
class DomainTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private const EDGE = 'edge.salora-platform.com';

    private FakeDnsResolver $dns;

    private FakeCertificateChecker $certs;

    private $orgA;

    private $orgB;

    private $adminA;

    private $adminB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        config(['salora.domains.edge_hostname' => self::EDGE, 'salora.domains.edge_addresses' => ['203.0.113.10'], 'salora.edge.shared_secret' => 'edge-secret-for-tests']);
        $this->dns = new FakeDnsResolver;
        $this->certs = new FakeCertificateChecker;
        $this->app->instance(DnsResolver::class, $this->dns);
        $this->app->instance(CertificateChecker::class, $this->certs);
        $this->seedReferenceData();
        $this->orgA = $this->makeOrg('Org A', 'professional');
        $this->orgB = $this->makeOrg('Org B', 'professional');
        $this->adminA = $this->member($this->orgA, 'Hospital Administrator');
        $this->adminB = $this->member($this->orgB, 'Hospital Administrator');
    }

    private function registry(): DomainRegistry
    {
        return app(DomainRegistry::class);
    }

    private function register($org, string $host, string $purpose = 'staff_portal'): TenantDomain
    {
        return $this->registry()->register($org, $host, $purpose, null);
    }

    private function token(TenantDomain $d): string
    {
        return $d->refresh()->verification_token;
    }

    private function proveOwnership(TenantDomain $d): void
    {
        $this->dns->setTxt('_salora-verification.'.$d->hostname, 'salora-verify='.$this->token($d));
    }

    private function proveRouting(TenantDomain $d): void
    {
        $this->dns->setCname($d->hostname, self::EDGE);
    }

    /** Register and take a domain all the way to active. */
    private function activeDomain($org, string $host, string $purpose = 'staff_portal'): TenantDomain
    {
        $d = $this->register($org, $host, $purpose);
        $this->proveOwnership($d);
        $this->proveRouting($d);
        $this->certs->serving($host);
        $this->registry()->verify($d);

        return $d->refresh();
    }

    // ---------------------------------------------------------------- D: lifecycle

    public function test_d1_two_organizations_keep_their_own_domains_on_shared_infrastructure(): void
    {
        $a = $this->activeDomain($this->orgA, 'portal.stmarys.com.ng');
        $b = $this->activeDomain($this->orgB, 'portal.cityclinic.com.ng');
        $this->assertSame('active', $a->status);
        $this->assertSame('active', $b->status);

        $listA = $this->actingAsMember($this->adminA, $this->orgA)->getJson('/api/v1/domains')->assertOk()->json('data');
        $this->assertSame(['portal.stmarys.com.ng'], array_column($listA, 'hostname'));
        $listB = $this->actingAsMember($this->adminB, $this->orgB)->getJson('/api/v1/domains')->assertOk()->json('data');
        $this->assertSame(['portal.cityclinic.com.ng'], array_column($listB, 'hostname'));
    }

    public function test_d2_txt_alone_cannot_activate(): void
    {
        $d = $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->proveOwnership($d);
        $this->certs->serving($d->hostname);
        $this->registry()->verify($d);
        $this->assertSame('ownership_verified', $d->refresh()->status);
        $this->assertFalse($this->registry()->edgeMayIssue($d->hostname));
    }

    public function test_d2_routing_alone_cannot_activate(): void
    {
        $d = $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->proveRouting($d);
        $this->certs->serving($d->hostname);
        $result = $this->registry()->verify($d);
        $this->assertSame('pending_verification', $d->refresh()->status);
        $this->assertFalse($result['checks'][0]['ok']);
    }

    public function test_d3_both_proofs_and_a_certificate_activate_and_are_audited(): void
    {
        $d = $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->proveOwnership($d);
        $this->proveRouting($d);
        $this->registry()->verify($d);
        $this->assertSame('certificate_pending', $d->refresh()->status, 'No certificate yet: not active.');
        $this->assertNull($d->activated_at);

        $this->certs->serving($d->hostname);
        $this->registry()->verify($d);
        $d->refresh();
        $this->assertSame('active', $d->status);
        $this->assertNotNull($d->activated_at);
        $this->assertNull($d->verification_token, 'The token is erased once ownership is proven.');
        $this->assertTrue($d->isPrimary());
        foreach (['domain.registered', 'domain.ownership_verified', 'domain.routing_verified', 'domain.activated'] as $action) {
            $this->assertTrue(AuditLog::query()->withoutGlobalScopes()->where('action', $action)->where('entity_id', $d->id)->exists(), $action);
        }
    }

    public function test_d3_a_wrong_txt_value_does_not_verify(): void
    {
        $d = $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->dns->setTxt('_salora-verification.portal.stmarys.com.ng', 'salora-verify=not-the-token');
        $this->registry()->verify($d);
        $this->assertSame('pending_verification', $d->refresh()->status);
    }

    public function test_d3_an_untrusted_or_mismatched_certificate_does_not_activate(): void
    {
        foreach (['untrusted', 'mismatch', 'expired', 'unreachable'] as $i => $status) {
            $host = "p{$i}.stmarys.com.ng";
            $d = $this->register($this->orgA, $host);
            $this->proveOwnership($d);
            $this->proveRouting($d);
            $this->certs->status($host, $status);
            $this->registry()->verify($d);
            $this->assertSame('certificate_pending', $d->refresh()->status, $status);
        }
    }

    public function test_d3_stale_verification_fails_and_can_be_restarted_with_a_new_token(): void
    {
        $d = $this->register($this->orgA, 'portal.stmarys.com.ng');
        $old = $this->token($d);
        $this->travel(8)->days();
        $this->assertSame(1, $this->registry()->expireStale());
        $this->assertSame('failed', $d->refresh()->status);
        $this->registry()->retry($d);
        $d->refresh();
        $this->assertSame('pending_verification', $d->status);
        $this->assertNotSame($old, $d->verification_token);
    }

    public function test_d4_unknown_unverified_suspended_and_removed_hosts_are_refused(): void
    {
        config(['salora.deployment.enforce_hosts' => true, 'salora.deployment.platform_hosts' => ['api.salora-platform.com']]);
        $pending = $this->register($this->orgA, 'pending.stmarys.com.ng');
        $active = $this->activeDomain($this->orgA, 'portal.stmarys.com.ng');

        $this->get('http://unknown.example.com/api/v1/health')->assertNotFound()->assertJsonPath('error.code', 'host_not_recognized');
        $this->get('http://'.$pending->hostname.'/api/v1/health')->assertNotFound();
        $this->get('http://api.salora-platform.com/api/v1/health')->assertOk();
        $this->get('http://'.$active->hostname.'/api/v1/health')->assertOk();

        $this->registry()->suspend($active, 'Billing dispute under review');
        $this->get('http://'.$active->hostname.'/api/v1/health')->assertNotFound();

        $this->registry()->remove($active);
        $this->get('http://'.$active->hostname.'/api/v1/health')->assertNotFound();
    }

    public function test_d5_host_config_gives_branding_only_for_an_active_domain(): void
    {
        $d = $this->activeDomain($this->orgA, 'portal.stmarys.com.ng');
        $this->actingAsMember($this->adminA, $this->orgA)->putJson('/api/v1/organization/branding', ['display_name' => "St Mary's", 'primary_color' => '#0a7d5a'])->assertOk();

        $res = $this->get('http://'.$d->hostname.'/api/v1/host/config')->assertOk();
        $res->assertJsonPath('data.branding.display_name', "St Mary's")->assertJsonPath('data.branding.primary_color', '#0a7d5a');
        $this->assertStringNotContainsString($this->orgA->id, $res->getContent(), 'No internal ids in the public response.');

        $this->get('http://nobody.stmarys.com.ng/api/v1/host/config')->assertNotFound();
        $this->registry()->suspend($d, 'Suspended for the test');
        $this->get('http://'.$d->hostname.'/api/v1/host/config')->assertNotFound();
    }

    public function test_d6_suspend_and_reinstate_follow_the_rules(): void
    {
        $d = $this->activeDomain($this->orgA, 'portal.stmarys.com.ng');
        $this->registry()->suspend($d, 'Investigating abuse');
        $this->assertSame('suspended', $d->refresh()->status);
        $this->assertFalse($d->isPrimary());
        $this->assertFalse($this->registry()->edgeMayIssue($d->hostname));

        $this->dns->clear($d->hostname);                       // routing gone: cannot come back
        try {
            $this->registry()->reinstate($d);
            $this->fail('Reinstated without routing.');
        } catch (DomainException $e) {
            $this->assertSame('verification_failed', $e->errorCode);
        }
        $this->assertSame('suspended', $d->refresh()->status);

        $this->proveRouting($d);
        $this->registry()->reinstate($d);
        $this->assertSame('active', $d->refresh()->status);
    }

    public function test_d7_one_primary_per_purpose_and_it_can_move(): void
    {
        $a = $this->activeDomain($this->orgA, 'a.stmarys.com.ng');
        $b = $this->activeDomain($this->orgA, 'b.stmarys.com.ng');
        $this->assertTrue($a->isPrimary());
        $this->assertFalse($b->refresh()->isPrimary());
        $this->registry()->makePrimary($b);
        $this->assertTrue($b->refresh()->isPrimary());
        $this->assertFalse($a->refresh()->isPrimary());
        $this->assertSame(1, TenantDomain::query()->where('organization_id', $this->orgA->id)->whereNotNull('primary_slot')->count());
        $patient = $this->activeDomain($this->orgA, 'patients.stmarys.com.ng', 'patient_portal');
        $this->assertTrue($patient->isPrimary(), 'A different purpose has its own primary.');
    }

    public function test_d7_a_domain_that_is_not_active_cannot_be_primary(): void
    {
        $d = $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->expectException(DomainException::class);
        $this->registry()->makePrimary($d);
    }

    public function test_d8_hostnames_are_normalised_and_bad_ones_refused(): void
    {
        $this->assertSame('portal.stmarys.com.ng', Hostname::normalize('  Portal.StMarys.com.ng. '));
        foreach (['https://portal.stmarys.com.ng', 'portal.stmarys.com.ng:8080', '*.stmarys.com.ng', '203.0.113.9', 'localhost', 'intranet.internal', 'single', 'bad_name.stmarys.com.ng', 'a..b.com', str_repeat('a', 64).'.com'] as $bad) {
            try {
                Hostname::normalize($bad);
                $this->fail("Accepted: $bad");
            } catch (DomainException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_d8_platform_hosts_cannot_be_claimed(): void
    {
        config(['salora.deployment.platform_hosts' => ['salora-platform.com', '*.salora-platform.com']]);
        foreach (['salora-platform.com', 'hospital.salora-platform.com', self::EDGE] as $host) {
            try {
                $this->register($this->orgA, $host);
                $this->fail("Registered $host");
            } catch (DomainException $e) {
                $this->assertSame('hostname_reserved', $e->errorCode, $host);
            }
        }
    }

    public function test_d8_a_hostname_belongs_to_one_organization_and_the_refusal_names_nobody(): void
    {
        $this->register($this->orgA, 'portal.stmarys.com.ng');
        try {
            $this->register($this->orgB, 'Portal.StMarys.com.ng');
            $this->fail('Registered a hostname held by another organization.');
        } catch (DomainException $e) {
            $this->assertSame('hostname_unavailable', $e->errorCode);
            $this->assertStringNotContainsString('Org A', $e->getMessage());
        }
        try {
            $this->register($this->orgA, 'portal.stmarys.com.ng');
            $this->fail('Registered twice.');
        } catch (DomainException $e) {
            $this->assertSame('already_registered', $e->errorCode);
        }
    }

    public function test_d8_a_removed_hostname_is_held_for_the_cooling_off_then_released(): void
    {
        $d = $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->registry()->remove($d);
        try {
            $this->register($this->orgB, 'portal.stmarys.com.ng');
            $this->fail('Another organization took it during cooling-off.');
        } catch (DomainException $e) {
            $this->assertSame('hostname_unavailable', $e->errorCode);
        }
        $again = $this->register($this->orgA, 'portal.stmarys.com.ng');        // the same organization may take it back, with fresh proof
        $this->assertSame('pending_verification', $again->status);
        $this->assertSame($d->id, $again->id);

        $this->registry()->remove($again);
        $this->travel(31)->days();
        $this->assertSame(1, $this->registry()->releaseRemoved());
        $this->assertSame('pending_verification', $this->register($this->orgB, 'portal.stmarys.com.ng')->status);
    }

    public function test_d8_the_number_of_domains_is_limited(): void
    {
        config(['salora.domains.max_per_organization' => 2]);
        $this->register($this->orgA, 'a.stmarys.com.ng');
        $this->register($this->orgA, 'b.stmarys.com.ng');
        $this->expectException(DomainException::class);
        $this->register($this->orgA, 'c.stmarys.com.ng');
    }

    public function test_d8_a_facility_of_another_organization_is_refused(): void
    {
        $facilityB = $this->makeFacility($this->orgB, 'B1');
        try {
            $this->registry()->register($this->orgA, 'portal.stmarys.com.ng', 'staff_portal', $facilityB->id);
            $this->fail("Mapped a domain to another organization's facility.");
        } catch (DomainException $e) {
            $this->assertSame('facility_invalid', $e->errorCode);
        }
        $facilityA = $this->makeFacility($this->orgA, 'A1');
        $this->assertSame($facilityA->id, $this->registry()->register($this->orgA, 'portal.stmarys.com.ng', 'staff_portal', $facilityA->id)->facility_id);
    }

    public function test_d9_apex_domains_can_prove_routing_with_an_address(): void
    {
        $d = $this->register($this->orgA, 'stmarys.com.ng');
        $this->proveOwnership($d);
        $this->dns->setAddresses($d->hostname, '203.0.113.10');
        $this->registry()->verify($d);
        $this->assertSame('certificate_pending', $d->refresh()->status);
    }

    // ---------------------------------------------------------------- the edge's question

    public function test_d9_edge_allows_only_verified_domains_and_only_with_the_secret(): void
    {
        $pending = $this->register($this->orgA, 'pending.stmarys.com.ng');
        $d = $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->proveOwnership($d);
        $this->proveRouting($d);
        $this->registry()->verify($d);                       // certificate_pending: the edge must be allowed to issue now

        $h = ['X-Edge-Secret' => 'edge-secret-for-tests'];
        $this->getJson('/api/internal/domains/allowed?domain=portal.stmarys.com.ng', $h)->assertOk()->assertJsonPath('allowed', true);
        $this->getJson('/api/internal/domains/allowed?domain=PORTAL.stmarys.com.ng.', $h)->assertOk();
        $this->getJson('/api/internal/domains/allowed?domain=pending.stmarys.com.ng', $h)->assertNotFound();
        $this->getJson('/api/internal/domains/allowed?domain=unknown.stmarys.com.ng', $h)->assertNotFound();
        $this->getJson('/api/internal/domains/allowed?domain=not%20a%20host', $h)->assertNotFound();
        $this->getJson('/api/internal/domains/allowed?domain=portal.stmarys.com.ng')->assertForbidden();
        $this->getJson('/api/internal/domains/allowed?domain=portal.stmarys.com.ng', ['X-Edge-Secret' => 'wrong'])->assertForbidden();

        $this->registry()->suspend($d, 'Suspended for the test');
        $this->getJson('/api/internal/domains/allowed?domain=portal.stmarys.com.ng', $h)->assertNotFound();
        $this->assertSame('pending_verification', $pending->refresh()->status);
    }

    public function test_d9_edge_refuses_everything_when_no_secret_is_configured(): void
    {
        config(['salora.edge.shared_secret' => null]);
        $this->getJson('/api/internal/domains/allowed?domain=x.stmarys.com.ng', ['X-Edge-Secret' => ''])->assertStatus(503);
    }

    // ---------------------------------------------------------------- X: cross-tenant

    public function test_x1_a_client_supplied_organization_id_is_ignored(): void
    {
        $res = $this->actingAsMember($this->adminA, $this->orgA)->postJson('/api/v1/domains', ['hostname' => 'portal.stmarys.com.ng', 'purpose' => 'staff_portal', 'organization_id' => $this->orgB->id])->assertCreated();
        $this->assertSame($this->orgA->id, TenantDomain::query()->findOrFail($res->json('data.id'))->organization_id);
    }

    public function test_x2_another_organizations_domain_is_invisible_and_untouchable(): void
    {
        $b = $this->register($this->orgB, 'portal.cityclinic.com.ng');
        $this->actingAsMember($this->adminA, $this->orgA);
        $this->getJson('/api/v1/domains/'.$b->id)->assertNotFound();
        $this->postJson("/api/v1/domains/{$b->id}/verify")->assertNotFound();
        $this->postJson("/api/v1/domains/{$b->id}/suspend", ['reason' => 'trying something'])->assertNotFound();
        $this->deleteJson('/api/v1/domains/'.$b->id)->assertNotFound();
        $this->assertSame('pending_verification', $b->refresh()->status);
    }

    public function test_x2_signing_in_through_another_organizations_domain_grants_nothing(): void
    {
        config(['salora.deployment.enforce_hosts' => true, 'salora.deployment.platform_hosts' => ['api.salora-platform.com']]);
        $b = $this->activeDomain($this->orgB, 'portal.cityclinic.com.ng');
        $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->actingAsMember($this->adminA, $this->orgA);
        // Org A's administrator, arriving on org B's domain, still sees only org A's data: the host decides presentation, never access.
        $res = $this->getJson('http://'.$b->hostname.'/api/v1/domains')->assertOk();
        $this->assertSame(['portal.stmarys.com.ng'], array_column($res->json('data'), 'hostname'));
    }

    public function test_x4_the_new_tables_enforce_the_facility_organization_pair(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Composite foreign keys are enforced on MySQL; this check runs there.');
        }
        $facilityB = $this->makeFacility($this->orgB, 'B1');
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('tenant_domains')->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $this->orgA->id, 'facility_id' => $facilityB->id, 'hostname' => 'x.stmarys.com.ng',
            'purpose' => 'staff_portal', 'status' => 'pending_verification', 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---------------------------------------------------------------- authorization

    public function test_domain_management_needs_the_permission(): void
    {
        $clerk = $this->member($this->orgA, 'Receptionist');
        $this->actingAsMember($clerk, $this->orgA);
        $this->getJson('/api/v1/domains')->assertForbidden();
        $this->postJson('/api/v1/domains', ['hostname' => 'x.stmarys.com.ng', 'purpose' => 'staff_portal'])->assertForbidden();
        $this->getJson('/api/v1/deployment')->assertForbidden();
    }

    public function test_the_admin_api_registers_shows_instructions_and_verifies(): void
    {
        $this->actingAsMember($this->adminA, $this->orgA);
        $res = $this->postJson('/api/v1/domains', ['hostname' => 'portal.stmarys.com.ng', 'purpose' => 'staff_portal'])->assertCreated();
        $id = $res->json('data.id');
        $instructions = collect($res->json('data.dns_instructions'));
        $txt = $instructions->firstWhere('type', 'TXT');
        $this->assertSame('_salora-verification.portal.stmarys.com.ng', $txt['name']);
        $this->assertStringStartsWith('salora-verify=', $txt['value']);
        $this->assertSame(self::EDGE, $instructions->firstWhere('type', 'CNAME')['value']);

        $first = $this->postJson("/api/v1/domains/$id/verify")->assertOk();
        $this->assertFalse($first->json('checks.0.ok'));
        $this->dns->setTxt($txt['name'], $txt['value']);
        $this->dns->setCname('portal.stmarys.com.ng', self::EDGE);
        $this->certs->serving('portal.stmarys.com.ng');
        $this->postJson("/api/v1/domains/$id/verify")->assertOk()->assertJsonPath('data.status', 'active')->assertJsonMissingPath('data.dns_instructions');
        $this->assertStringNotContainsString('salora-verify=', $this->getJson("/api/v1/domains/$id")->getContent());
    }

    public function test_the_deployment_summary_is_scoped_to_the_organization(): void
    {
        $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->register($this->orgB, 'portal.cityclinic.com.ng');
        $this->actingAsMember($this->adminA, $this->orgA)->getJson('/api/v1/deployment')->assertOk()->assertJsonPath('data.domains', 1)->assertJsonPath('data.model', 'shared_saas');
    }

    public function test_platform_staff_can_see_and_suspend_domains_but_tenant_users_cannot(): void
    {
        $d = $this->activeDomain($this->orgA, 'portal.stmarys.com.ng');
        $this->actingAsMember($this->adminA, $this->orgA)->getJson('/api/v1/platform/domains')->assertForbidden();

        $this->actingAsMember($this->platformUser('platform_admin'));
        $this->getJson('/api/v1/platform/domains')->assertOk()->assertJsonPath('data.0.hostname', 'portal.stmarys.com.ng')->assertJsonPath('data.0.organization_name', 'Org A');
        $this->postJson("/api/v1/platform/domains/{$d->id}/suspend", ['reason' => 'Abuse report received'])->assertOk()->assertJsonPath('data.status', 'suspended');

        $this->actingAsMember($this->platformUser('support_admin'));
        $this->getJson('/api/v1/platform/domains')->assertOk();
        $this->postJson("/api/v1/platform/domains/{$d->id}/reinstate")->assertForbidden();
    }

    public function test_platform_deployments_register_and_assign_with_the_single_tenant_rule(): void
    {
        $this->actingAsMember($this->platformUser('platform_admin'));
        $dedicated = $this->postJson('/api/v1/platform/deployments', ['name' => 'stmarys-dedicated', 'model' => 'dedicated_cloud', 'region' => 'ng-lagos',
            'environment' => ['kind' => 'production', 'base_url' => 'https://hms.stmarys.com.ng', 'edge_hostname' => 'Edge.StMarys.com.ng']])->assertCreated()->json('data');
        $this->assertSame('edge.stmarys.com.ng', $dedicated['environments'][0]['edge_hostname']);
        $this->putJson("/api/v1/platform/organizations/{$this->orgA->id}/deployment", ['instance_id' => $dedicated['id']])->assertOk();
        $this->putJson("/api/v1/platform/organizations/{$this->orgB->id}/deployment", ['instance_id' => $dedicated['id']])->assertStatus(422)->assertJsonPath('error.code', 'instance_single_tenant');
        $this->postJson('/api/v1/platform/deployments', ['name' => 'stmarys-dedicated', 'model' => 'dedicated_cloud'])->assertStatus(422);
        $this->assertStringNotContainsString('database_ref', json_encode($this->getJson('/api/v1/platform/deployments')->json()), 'No connection details are shown.');
    }

    public function test_an_organization_on_a_dedicated_environment_routes_to_that_environments_edge(): void
    {
        $this->actingAsMember($this->platformUser('platform_admin'));
        $inst = $this->postJson('/api/v1/platform/deployments', ['name' => 'stmarys-dedicated', 'model' => 'dedicated_cloud',
            'environment' => ['kind' => 'production', 'edge_hostname' => 'edge.stmarys.com.ng']])->json('data');
        $this->putJson("/api/v1/platform/organizations/{$this->orgA->id}/deployment", ['instance_id' => $inst['id']])->assertOk();
        $d = $this->register($this->orgA->refresh(), 'portal.stmarys.com.ng');
        $this->assertContains('edge.stmarys.com.ng', array_column($this->registry()->instructions($d), 'value'));
        $this->proveOwnership($d);
        $this->dns->setCname($d->hostname, self::EDGE);                  // the shared edge is the WRONG target for this organization
        $this->registry()->verify($d);
        $this->assertSame('ownership_verified', $d->refresh()->status);
        $this->dns->setCname($d->hostname, 'edge.stmarys.com.ng');
        $this->registry()->verify($d);
        $this->assertSame('certificate_pending', $d->refresh()->status);
    }

    // ---------------------------------------------------------------- scheduled upkeep and the certificate monitor

    public function test_upkeep_verifies_pending_domains_and_records_certificate_state(): void
    {
        $d = $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->proveOwnership($d);
        $this->proveRouting($d);
        $this->certs->serving($d->hostname);
        Artisan::call('domains:upkeep', ['task' => 'verify-pending']);
        $this->assertSame('active', $d->refresh()->status);

        $this->certs->serving($d->hostname, 5);
        Artisan::call('domains:upkeep', ['task' => 'check-certificates']);
        $this->assertSame('expiring', $d->refresh()->certificate_status);
        $this->assertSame('active', $d->status, 'A certificate warning does not take a domain down.');

        $this->certs->status($d->hostname, 'expired');
        Artisan::call('domains:upkeep', ['task' => 'check-certificates']);
        $this->assertSame('expired', $d->refresh()->certificate_status);
        $this->assertTrue(AuditLog::query()->withoutGlobalScopes()->where('action', 'domain.certificate_status_changed')->where('entity_id', $d->id)->exists());
    }

    public function test_upkeep_survives_a_failing_dependency(): void
    {
        $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->app->forgetInstance(DomainRegistry::class);
        $this->app->instance(DnsResolver::class, new class implements DnsResolver
        {
            public function txt(string $name): array
            {
                throw new \RuntimeException('resolver down');
            }

            public function cname(string $host): array
            {
                return [];
            }

            public function addresses(string $host): array
            {
                return [];
            }
        });
        $this->assertSame(0, Artisan::call('domains:upkeep', ['task' => 'verify-pending']));
    }

    public function test_a_removed_domain_disappears_from_the_admin_list(): void
    {
        $d = $this->register($this->orgA, 'portal.stmarys.com.ng');
        $this->actingAsMember($this->adminA, $this->orgA)->deleteJson('/api/v1/domains/'.$d->id)->assertOk();
        $this->getJson('/api/v1/domains')->assertOk()->assertJsonCount(0, 'data');
    }
}
