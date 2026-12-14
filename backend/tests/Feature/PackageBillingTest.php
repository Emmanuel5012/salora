<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Platform\Services\SubscriptionBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Package limits on people and facilities, and what the platform bills an organization for its package. */
class PackageBillingTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seedReferenceData();
    }

    private function activate($org): void
    {
        DB::table('subscriptions')->where('organization_id', $org->id)->update(['status' => 'active', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
    }

    private function newUser(string $email): array
    {
        return ['name' => 'Staff '.$email, 'email' => $email, 'roles' => ['Nurse']];
    }

    public function test_a_package_limits_how_many_facilities_and_people_an_organization_can_have(): void
    {
        $org = $this->makeOrg('Std', 'starter');   // 1 facility, 25 people
        $this->makeFacility($org, 'F1');
        $owner = $this->member($org, 'Organization Owner');
        $as = $this->actingAsMember($owner, $org);

        $as->postJson('/api/v1/facilities', ['name' => 'Second site', 'code' => 'S2', 'type' => 'clinic'])->assertStatus(403)->assertJsonPath('error.code', 'package_limit');
        $this->assertSame(['facilities' => 1, 'users' => 2], array_intersect_key($as->getJson('/api/v1/organization/entitlements')->json('data.usage'), ['facilities' => 1, 'users' => 2]));

        // a contract allowance lifts the limit for this organization only
        $this->actingAsMember($this->platformUser('platform_admin'))->putJson("/api/v1/platform/organizations/{$org->id}/entitlements", ['overrides' => ['max_facilities' => 2, 'max_users' => 4], 'reason' => 'Contract 2026-31'])->assertOk();
        $this->actingAsMember($owner, $org)->postJson('/api/v1/facilities', ['name' => 'Second site', 'code' => 'S2', 'type' => 'clinic'])->assertCreated();
        $this->actingAsMember($owner, $org)->postJson('/api/v1/facilities', ['name' => 'Third site', 'code' => 'S3', 'type' => 'clinic'])->assertStatus(403);

        $this->actingAsMember($owner, $org)->postJson('/api/v1/users', $this->newUser('one@example.test'))->assertCreated();
        $this->actingAsMember($owner, $org)->postJson('/api/v1/users', $this->newUser('two@example.test'))->assertCreated();
        $this->actingAsMember($owner, $org)->postJson('/api/v1/users', $this->newUser('three@example.test'))->assertStatus(403)->assertJsonPath('error.code', 'package_limit');

        // another organization on the same package is not affected by that contract
        $other = $this->makeOrg('Other', 'starter');
        $this->makeFacility($other, 'F1');
        $this->actingAsMember($this->member($other, 'Organization Owner'), $other)->postJson('/api/v1/facilities', ['name' => 'Second site', 'code' => 'S2', 'type' => 'clinic'])->assertStatus(403);

        // a closed facility does not count; reopening one that would exceed the limit is refused
        DB::table('facilities')->where('organization_id', $org->id)->where('code', 'S2')->update(['status' => 'inactive']);
        $this->actingAsMember($owner, $org)->postJson('/api/v1/facilities', ['name' => 'Third site', 'code' => 'S3', 'type' => 'clinic'])->assertCreated();
        $closed = DB::table('facilities')->where('organization_id', $org->id)->where('code', 'S2')->value('id');
        $this->actingAsMember($owner, $org)->patchJson("/api/v1/facilities/{$closed}", ['status' => 'active'])->assertStatus(403)->assertJsonPath('error.code', 'package_limit');

        // enterprise has no limit
        $big = $this->makeOrg('Big', 'enterprise');
        $this->makeFacility($big, 'F1');
        $this->actingAsMember($this->member($big, 'Organization Owner'), $big)->postJson('/api/v1/facilities', ['name' => 'Second site', 'code' => 'S2', 'type' => 'clinic'])->assertCreated();
    }

    public function test_prices_are_set_by_the_platform_and_a_period_end_issues_one_invoice_at_that_price(): void
    {
        $org = $this->makeOrg('Pro', 'professional');
        $admin = $this->platformUser('platform_admin');
        $this->actingAsMember($admin)->patchJson('/api/v1/platform/plans/professional', ['price_minor' => 25000000, 'reason' => 'Price list 2027'])->assertOk()->assertJsonPath('data.price_minor', 25000000);
        $this->patchJson('/api/v1/platform/plans/professional', ['price_minor' => -5, 'reason' => 'bad value here'])->assertStatus(422);
        $this->patchJson('/api/v1/platform/plans/professional', ['price_minor' => 1])->assertStatus(422);
        $this->assertTrue(AuditLog::query()->where('action', 'platform.plan.updated')->exists());
        $this->actingAsMember($this->platformUser('support_admin'))->patchJson('/api/v1/platform/plans/professional', ['price_minor' => 1, 'reason' => 'not allowed to'])->assertForbidden();

        $this->activate($org);
        $sub = DB::table('subscriptions')->where('organization_id', $org->id)->first();
        $this->assertSame(0, app(SubscriptionBilling::class)->billDue(), 'Nothing is due in the first period.');

        $at = Carbon::parse($sub->current_period_end)->addDay();
        $this->assertSame(1, app(SubscriptionBilling::class)->billDue($at));
        $this->assertSame(0, app(SubscriptionBilling::class)->billDue($at), 'Running it again changes nothing.');
        $inv = DB::table('subscription_invoices')->where('organization_id', $org->id)->first();
        $this->assertSame([25000000, 'issued', 'professional'], [(int) $inv->amount_minor, $inv->status, $inv->plan_code]);
        $this->assertSame('SUB-000001', $inv->number);
        $this->assertTrue(Carbon::parse(DB::table('subscriptions')->where('id', $sub->id)->value('current_period_end'))->gt($at), 'The period moved on.');

        // a later price change does not rewrite an issued invoice
        $this->actingAsMember($admin)->patchJson('/api/v1/platform/plans/professional', ['price_minor' => 30000000, 'reason' => 'Price rise next year'])->assertOk();
        $this->assertSame(25000000, (int) DB::table('subscription_invoices')->where('id', $inv->id)->value('amount_minor'));

        // a subscription missed for three months is billed for each period
        DB::table('subscriptions')->where('id', $sub->id)->update(['current_period_start' => $at->copy()->subMonth(), 'current_period_end' => $at->copy()->subDay()]);
        DB::table('subscription_invoices')->delete();
        $this->assertSame(2, app(SubscriptionBilling::class)->billDue($at->copy()->addMonth()->subDay()));

        // the free package is never invoiced
        $free = $this->makeOrg('Std', 'starter');
        $this->activate($free);
        $fsub = DB::table('subscriptions')->where('organization_id', $free->id)->first();
        $this->assertSame(0, app(SubscriptionBilling::class)->billDue(Carbon::parse($fsub->current_period_end)->addDay()));
        $this->assertSame(0, DB::table('subscription_invoices')->where('organization_id', $free->id)->count());
    }

    public function test_the_platform_records_payment_and_the_organization_sees_its_invoices(): void
    {
        $org = $this->makeOrg('Pro', 'professional');
        DB::table('subscription_plans')->where('code', 'professional')->update(['price_minor' => 25000000]);
        $this->activate($org);
        $sub = DB::table('subscriptions')->where('organization_id', $org->id)->first();
        app(SubscriptionBilling::class)->billDue(Carbon::parse($sub->current_period_end)->addDay());
        $id = DB::table('subscription_invoices')->value('id');

        $admin = $this->platformUser('platform_admin');
        $this->actingAsMember($admin)->getJson("/api/v1/platform/subscription-invoices?organization_id={$org->id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/platform/subscription-invoices?overdue=1')->assertOk()->assertJsonCount(0, 'data');
        Carbon::setTestNow(now()->addDays(80));
        $this->getJson('/api/v1/platform/subscription-invoices?overdue=1')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame('active', DB::table('subscriptions')->where('id', $sub->id)->value('status'), 'Nothing is switched off automatically.');
        Carbon::setTestNow();

        $this->postJson("/api/v1/platform/subscription-invoices/{$id}/paid", ['method' => 'bank_transfer'])->assertStatus(422);
        $this->postJson("/api/v1/platform/subscription-invoices/{$id}/paid", ['reference' => 'TRF-889', 'method' => 'bank_transfer'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->postJson("/api/v1/platform/subscription-invoices/{$id}/paid", ['reference' => 'TRF-890', 'method' => 'bank_transfer'])->assertStatus(409);
        $this->postJson("/api/v1/platform/subscription-invoices/{$id}/void", ['reason' => 'Raised in error'])->assertStatus(409);
        $this->assertTrue(AuditLog::query()->where('action', 'platform.subscription_invoice.paid')->exists());

        $mine = $this->actingAsMember($this->member($org, 'Hospital Administrator'), $org)->getJson('/api/v1/organization/invoices')->assertOk();
        $this->assertSame(['paid', 25000000], [$mine->json('data.0.status'), $mine->json('data.0.amount_minor')]);
        $other = $this->makeOrg('Other', 'professional');
        $this->assertSame([], $this->actingAsMember($this->member($other, 'Hospital Administrator'), $other)->getJson('/api/v1/organization/invoices')->json('data'), 'Each organization sees only its own.');
    }
}
