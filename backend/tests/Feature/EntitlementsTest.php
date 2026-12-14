<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Integration\IntegrationException;
use App\Modules\Integration\Services\ConnectionRegistry;
use App\Modules\Platform\Domains\DnsResolver;
use App\Modules\Platform\Domains\DomainException;
use App\Modules\Platform\Domains\DomainRegistry;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Modules\Platform\Services\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeDnsResolver;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Delivery phase 7: packages decide custom domains, webhooks, advanced authentication, deployment model and branding. Fails closed. */
class EntitlementsTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->app->instance(DnsResolver::class, new FakeDnsResolver);
        $this->seedReferenceData();
    }

    private function ent(): Entitlements
    {
        return app(Entitlements::class);
    }

    public function test_the_shipped_packages_match_the_published_table(): void
    {
        $codes = SubscriptionPlan::query()->pluck('name', 'code')->all();
        $this->assertSame('Standard', $codes['starter']);
        $this->assertSame('Marketplace listing', $codes['marketplace']);
        $this->assertSame(['starter', 'professional', 'enterprise', 'marketplace'], array_values(array_intersect(['starter', 'professional', 'enterprise', 'marketplace'], array_keys($codes))));

        $std = $this->ent()->resolve($this->makeOrg('Std', 'starter'))['values'];
        $this->assertSame([1, false, false, 'basic', ['shared_saas']], [$std['max_domains'], $std['webhooks'], $std['advanced_auth'], $std['branding'], $std['deployment_models']]);
        $pro = $this->ent()->resolve($this->makeOrg('Pro', 'professional'))['values'];
        $this->assertSame([5, true, false, 'full'], [$pro['max_domains'], $pro['webhooks'], $pro['advanced_auth'], $pro['branding']]);
        $ent = $this->ent()->resolve($this->makeOrg('Ent', 'enterprise'))['values'];
        $this->assertSame([null, true, true], [$ent['max_domains'], $ent['webhooks'], $ent['advanced_auth']]);
    }

    public function test_a_marketplace_only_organization_gets_the_marketplace_module_and_no_clinical_modules(): void
    {
        $org = $this->makeOrg('Listing only', 'marketplace');
        $this->assertTrue($org->hasModule('marketplace'));
        $this->assertTrue($org->hasModule('identity'));
        $this->assertFalse($org->hasModule('patients'));
        $this->assertFalse($org->hasModule('pharmacy'));
    }

    public function test_without_a_usable_subscription_everything_is_restricted(): void
    {
        $org = $this->makeOrg('Lapsed', 'enterprise');
        $this->assertTrue($this->ent()->allows($org, 'webhooks'));
        $this->inTenant($org, fn () => Subscription::query()->update(['status' => 'cancelled']));
        $this->assertFalse($this->ent()->allows($org, 'webhooks'));
        $this->assertFalse($this->ent()->allows($org, 'advanced_auth'));
        $this->assertSame(1, $this->ent()->value($org, 'max_domains'));
        $this->assertFalse($this->ent()->allowsModel($org, 'on_premises'));
        $this->assertFalse($this->ent()->allows('01NOSUCHORGANIZATION0000000', 'webhooks'));
    }

    public function test_the_domain_limit_follows_the_package(): void
    {
        $std = $this->makeOrg('Std', 'starter');
        $reg = app(DomainRegistry::class);
        $reg->register($std, 'one.std-hospital.ng', 'staff_portal', null);
        try {
            $reg->register($std, 'two.std-hospital.ng', 'staff_portal', null);
            $this->fail('a second domain should be refused on Standard');
        } catch (DomainException $e) {
            $this->assertSame('package_limit', $e->errorCode);
            $this->assertSame(403, $e->status);
        }
        $pro = $this->makeOrg('Pro', 'professional');
        foreach (range(1, 5) as $i) {
            $reg->register($pro, "d{$i}.pro-hospital.ng", 'staff_portal', null);
        }
        $this->expectException(DomainException::class);
        $reg->register($pro, 'd6.pro-hospital.ng', 'staff_portal', null);
    }

    public function test_enterprise_has_no_package_limit_but_the_platform_ceiling_still_applies(): void
    {
        config(['salora.domains.max_per_organization' => 3]);
        $org = $this->makeOrg('Big', 'enterprise');
        $reg = app(DomainRegistry::class);
        foreach (range(1, 3) as $i) {
            $reg->register($org, "x{$i}.big-hospital.ng", 'staff_portal', null);
        }
        try {
            $reg->register($org, 'x4.big-hospital.ng', 'staff_portal', null);
            $this->fail('the operator ceiling must still apply');
        } catch (DomainException $e) {
            $this->assertSame('domain_limit', $e->errorCode);
        }
    }

    public function test_webhooks_need_the_package_and_mtls_and_private_keys_need_enterprise(): void
    {
        $registry = app(ConnectionRegistry::class);
        $std = $this->makeOrg('Std', 'starter');
        $pro = $this->makeOrg('Pro', 'professional');
        $ent = $this->makeOrg('Ent', 'enterprise');

        $stdConn = $registry->create($std, 'push_webhook', ['events:read'])['connection'];
        $this->assertRefused(fn () => $registry->registerWebhook($stdConn, 'https://hospital.std-hospital.ng/hook', null), 'not_in_package');

        $proConn = $registry->create($pro, 'push_webhook', ['events:read'])['connection'];
        $registry->registerWebhook($proConn, 'https://hospital.pro-hospital.ng/hook', null);
        $this->assertRefused(fn () => $registry->create($this->makeOrg('Pro2', 'professional'), 'pull_connector', ['events:read'], null, null, true, str_repeat('a', 64)), 'not_in_package');
        $this->assertRefused(fn () => $registry->addPublicKey($proConn, 'not a key'), 'not_in_package');

        $entConn = $registry->create($ent, 'pull_connector', ['events:read'], null, null, true, str_repeat('b', 64))['connection'];
        $this->assertTrue($entConn->mtls_required);
    }

    public function test_an_organization_sees_its_package_and_usage_but_cannot_change_it(): void
    {
        $org = $this->makeOrg('Pro', 'professional');
        app(DomainRegistry::class)->register($org, 'a.pro-hospital.ng', 'staff_portal', null);
        $admin = $this->member($org, 'Hospital Administrator');
        $r = $this->actingAsMember($admin, $org)->getJson('/api/v1/organization/entitlements')->assertOk();
        $this->assertSame('professional', $r->json('data.plan'));
        $this->assertSame(5, $r->json('data.values.max_domains'));
        $this->assertSame(1, $r->json('data.usage.domains'));
        $this->putJson("/api/v1/platform/organizations/{$org->id}/entitlements", ['overrides' => ['advanced_auth' => true], 'reason' => 'trying it'])->assertForbidden();
    }

    public function test_a_platform_override_applies_to_one_organization_only_and_is_audited(): void
    {
        $a = $this->makeOrg('A', 'professional');
        $b = $this->makeOrg('B', 'professional');
        $this->actingAsMember($this->platformUser('platform_admin'));
        $r = $this->putJson("/api/v1/platform/organizations/{$a->id}/entitlements", ['overrides' => ['advanced_auth' => true, 'max_domains' => 12], 'reason' => 'Contract 2026-17'])->assertOk();
        $this->assertSame(['advanced_auth', 'max_domains'], $r->json('data.overridden'));
        $this->assertTrue($this->ent()->allows($a, 'advanced_auth'));
        $this->assertSame(12, $this->ent()->value($a, 'max_domains'));
        $this->assertFalse($this->ent()->allows($b, 'advanced_auth'));
        $this->assertSame(5, $this->ent()->value($b, 'max_domains'));
        $log = AuditLog::query()->where('action', 'platform.entitlements.overridden')->firstOrFail();
        $this->assertSame($a->id, $log->organization_id);

        $this->putJson("/api/v1/platform/organizations/{$a->id}/entitlements", ['overrides' => [], 'reason' => 'contract ended'])->assertOk();
        $this->assertFalse($this->ent()->allows($a, 'advanced_auth'));
    }

    public function test_overrides_are_validated_and_need_a_reason_and_the_right_role(): void
    {
        $org = $this->makeOrg('A', 'professional');
        $this->actingAsMember($this->platformUser('platform_admin'));
        $url = "/api/v1/platform/organizations/{$org->id}/entitlements";
        $this->putJson($url, ['overrides' => ['advanced_auth' => true]])->assertStatus(422);
        $this->putJson($url, ['overrides' => ['bogus' => true], 'reason' => 'x long enough'])->assertStatus(422);
        $this->putJson($url, ['overrides' => ['deployment_models' => ['mainframe']], 'reason' => 'x long enough'])->assertStatus(422);
        $this->putJson($url, ['overrides' => ['max_domains' => 0], 'reason' => 'x long enough'])->assertStatus(422);
        $this->assertFalse($this->ent()->allows($org, 'advanced_auth'));

        $this->actingAsMember($this->platformUser('support_admin'));
        $this->putJson($url, ['overrides' => ['advanced_auth' => true], 'reason' => 'x long enough'])->assertForbidden();
    }

    public function test_brand_colours_need_the_full_branding_package(): void
    {
        $std = $this->makeOrg('Std', 'starter');
        $pro = $this->makeOrg('Pro', 'professional');
        $this->actingAsMember($this->member($std, 'Organization Owner'), $std)->putJson('/api/v1/organization/branding', ['display_name' => 'Std Hospital', 'primary_color' => '#112233'])->assertForbidden();
        $this->putJson('/api/v1/organization/branding', ['display_name' => 'Std Hospital'])->assertOk();
        $this->actingAsMember($this->member($pro, 'Organization Owner'), $pro)->putJson('/api/v1/organization/branding', ['primary_color' => '#112233'])->assertOk();
    }

    public function test_a_deployment_instance_must_be_allowed_by_the_package(): void
    {
        $std = $this->makeOrg('Std', 'starter');
        $pro = $this->makeOrg('Pro', 'professional');
        $id = (string) \Illuminate\Support\Str::ulid();
        DB::table('deployment_instances')->insert(['id' => $id, 'name' => 'Dedicated 1', 'model' => 'dedicated_cloud', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAsMember($this->platformUser('platform_admin'));
        $this->putJson("/api/v1/platform/organizations/{$std->id}/deployment", ['instance_id' => $id])->assertStatus(422)->assertJsonPath('error.code', 'not_in_package');
        $this->putJson("/api/v1/platform/organizations/{$pro->id}/deployment", ['instance_id' => $id])->assertOk();
    }

    private function assertRefused(callable $fn, string $code): void
    {
        try {
            $fn();
            $this->fail("expected {$code}");
        } catch (IntegrationException|DomainException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }
}
