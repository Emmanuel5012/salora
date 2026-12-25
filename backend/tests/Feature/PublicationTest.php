<?php

namespace Tests\Feature;

use App\Modules\Integration\Models\IntegrationConnection;
use App\Modules\Integration\Models\ProviderPublicProfile;
use App\Modules\Integration\Services\ConnectionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Support\MakesConnections;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Delivery phase 3: what an externally hosted provider publishes, platform review, and what the public sees (test ids P1 to P6). */
class PublicationTest extends TestCase
{
    use MakesConnections, MakesTenants, RefreshDatabase;

    private $orgA;

    private $orgB;

    private IntegrationConnection $ca;

    private string $tokenA;

    private IntegrationConnection $cb;

    private string $tokenB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seedReferenceData();
        $this->orgA = $this->makeOrg('Grace Hospital Ltd', 'professional');
        $this->orgB = $this->makeOrg('City Clinic Ltd', 'professional');
        [$this->ca, $secretA] = $this->makeConnection($this->orgA);
        [$this->cb, $secretB] = $this->makeConnection($this->orgB);
        $this->tokenA = $this->tokenFor($this->ca, $secretA);
        $this->tokenB = $this->tokenFor($this->cb, $secretB);
    }

    private function profileBody(array $extra = []): array
    {
        return array_merge(['version' => 1, 'display_name' => 'Grace Hospital', 'facility_type' => 'hospital', 'summary' => 'A 120-bed general hospital.', 'description' => 'Full description.',
            'state' => 'Lagos', 'lga' => 'Ikeja', 'city' => 'Ikeja', 'address_line' => '1 Example Road', 'phone' => '08031234567', 'email' => 'info@grace.example.ng', 'website' => 'https://www.grace.example.ng',
            'opening_hours' => ['mon' => '08:00-17:00'], 'emergency_services' => true, 'accepts_booking_requests' => true, 'booking_response_window_hours' => 24, 'insurers_accepted' => ['Example Health Insurance']], $extra);
    }

    private function putAs(string $token, string $path, array $body)
    {
        return $this->asClient($token, $this->idem())->putJson('/integration/v1/'.$path, $body);
    }

    private function publishProfile(string $id = 'GRACE', array $extra = [], ?string $token = null)
    {
        return $this->putAs($token ?? $this->tokenA, "provider/profiles/$id", $this->profileBody($extra));
    }

    private function item(array $extra = []): array
    {
        return array_merge(['profile_external_id' => 'GRACE', 'version' => 1, 'name' => 'General consultation', 'category' => 'consultation', 'description' => 'See a doctor', 'price_from_minor' => 500000,
            'prep_instructions' => 'Bring previous results', 'turnaround_hours' => 1], $extra);
    }

    private function approve(string $id, bool $verified = false)
    {
        return $this->actingAsMember($this->platformUser('platform_admin'))->postJson("/api/v1/platform/provider-profiles/$id/review", ['decision' => 'approve', 'verified' => $verified]);
    }

    private function live(string $id = 'GRACE', bool $verified = false): ProviderPublicProfile
    {
        $r = $this->publishProfile($id)->assertOk();
        $profile = ProviderPublicProfile::query()->where('public_slug', $r->json('public_slug'))->firstOrFail();
        $this->approve($profile->id, $verified)->assertOk();
        $this->flushHeaders();

        return $profile->refresh();
    }

    // ---------------------------------------------------------------- P1: submission and review

    public function test_p1_a_published_profile_waits_for_review_and_is_invisible_until_approved(): void
    {
        $r = $this->publishProfile()->assertOk();
        $this->assertSame('pending_review', $r->json('status'));
        $this->assertSame('applied', $r->json('outcome'));
        $this->assertSame('grace-hospital', $r->json('public_slug'));
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/public/facilities')->json('data'));
    }

    public function test_p1_the_platform_approves_and_the_hospital_is_told_through_an_event(): void
    {
        $profile = $this->live('GRACE', true);
        $this->assertSame('published', $profile->status);
        $this->assertTrue($profile->verified);
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertOk()->assertJsonPath('data.display_name', 'Grace Hospital')->assertJsonPath('data.verified', true);

        $events = $this->asClient($this->tokenA)->getJson('/integration/v1/events')->assertOk()->json('events');
        $this->assertSame('profile.review_decided', $events[0]['type']);
        $this->assertSame(['external_id' => 'GRACE', 'status' => 'published', 'review_note' => null], $events[0]['data']);
    }

    public function test_p1_a_rejection_needs_a_note_and_suspension_hides_the_profile(): void
    {
        $r = $this->publishProfile()->assertOk();
        $id = ProviderPublicProfile::query()->where('public_slug', $r->json('public_slug'))->value('id');
        $admin = $this->platformUser('platform_admin');
        $this->actingAsMember($admin)->postJson("/api/v1/platform/provider-profiles/$id/review", ['decision' => 'reject'])->assertStatus(422);
        $this->postJson("/api/v1/platform/provider-profiles/$id/review", ['decision' => 'reject', 'note' => 'Add your licence details to the description'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson("/api/v1/platform/provider-profiles/$id/review", ['decision' => 'approve', 'verified' => true])->assertOk();
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertOk();
        $this->postJson("/api/v1/platform/provider-profiles/$id/review", ['decision' => 'suspend', 'note' => 'Complaint under investigation'])->assertOk()->assertJsonPath('data.verified', false);
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertNotFound();
    }

    public function test_p1_only_the_right_platform_roles_can_review(): void
    {
        $r = $this->publishProfile()->assertOk();
        $id = ProviderPublicProfile::query()->where('public_slug', $r->json('public_slug'))->value('id');
        $this->actingAsMember($this->member($this->orgA, 'Hospital Administrator'), $this->orgA)->postJson("/api/v1/platform/provider-profiles/$id/review", ['decision' => 'approve'])->assertForbidden();
        $this->actingAsMember($this->platformUser('support_admin'))->postJson("/api/v1/platform/provider-profiles/$id/review", ['decision' => 'approve'])->assertForbidden();
        $this->actingAsMember($this->platformUser('platform_admin'))->getJson('/api/v1/platform/provider-profiles?status=pending_review')->assertOk()->assertJsonCount(1, 'data');
    }

    // ---------------------------------------------------------------- P2: versions and material changes

    public function test_p2_versions_make_replays_and_reordering_safe(): void
    {
        $this->publishProfile('GRACE', ['version' => 5, 'summary' => 'Five'])->assertJsonPath('outcome', 'applied');
        $this->publishProfile('GRACE', ['version' => 5, 'summary' => 'Five again'])->assertJsonPath('outcome', 'unchanged');
        $this->publishProfile('GRACE', ['version' => 4, 'summary' => 'Four'])->assertJsonPath('outcome', 'stale');
        $this->assertSame('Five', ProviderPublicProfile::query()->firstOrFail()->summary);
        $this->publishProfile('GRACE', ['version' => 6, 'summary' => 'Six'])->assertJsonPath('outcome', 'applied')->assertJsonPath('version', 6);
        $this->assertSame('Six', ProviderPublicProfile::query()->firstOrFail()->summary);
    }

    public function test_p2_changing_identity_or_contact_sends_an_approved_profile_back_to_review(): void
    {
        $profile = $this->live('GRACE', true);
        $this->publishProfile('GRACE', ['version' => 2, 'description' => 'A better description', 'opening_hours' => ['mon' => '07:00-18:00']])->assertJsonPath('status', 'published');
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertOk()->assertJsonPath('data.verified', true)->assertJsonPath('data.description', 'A better description');

        $this->publishProfile('GRACE', ['version' => 3, 'phone' => '08039999999'])->assertJsonPath('status', 'pending_review');
        $this->assertFalse($profile->refresh()->verified);
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertNotFound();
    }

    public function test_p2_withdrawing_removes_it_and_publishing_again_goes_back_to_review(): void
    {
        $this->live();
        $this->asClient($this->tokenA, $this->idem())->deleteJson('/integration/v1/provider/profiles/GRACE')->assertOk()->assertJsonPath('status', 'withdrawn');
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertNotFound();
        $this->publishProfile('GRACE', ['version' => 2])->assertJsonPath('status', 'pending_review')->assertJsonPath('outcome', 'applied');
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertNotFound();
    }

    public function test_p2_slugs_never_collide_with_each_other_or_with_local_listings(): void
    {
        $this->assertSame('grace-hospital', $this->publishProfile('GRACE')->json('public_slug'));
        $this->assertSame('grace-hospital-2', $this->publishProfile('GRACE-2', [], $this->tokenB)->json('public_slug'));
    }

    /** A local (portal) listing for a new organization, approved and public. Returns its public slug. */
    private function liveLocal(string $name, string $org): string
    {
        $local = $this->makeOrg($org, 'professional');
        $facility = $this->makeFacility($local, 'L1');
        $manager = $this->member($local, 'Facility Manager', [$facility->id]);
        $p = $this->actingAsMember($manager, $local)->putJson("/api/v1/facilities/{$facility->id}/marketplace-profile", ['display_name' => $name, 'facility_type' => 'hospital', 'summary' => 'A hospital', 'description' => 'Full description.',
            'state' => 'Lagos', 'lga' => 'Ikeja', 'city' => 'Ikeja', 'address_line' => '2 Allen Avenue', 'phone' => '+234 803 000 0000'])->assertSuccessful()->json('data');
        $this->postJson("/api/v1/marketplace-profiles/{$p['id']}/services", ['name' => 'Consult', 'category' => 'consultation'])->assertCreated();
        $this->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertOk();
        $this->actingAsMember($this->platformUser('platform_admin'))->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve'])->assertOk();
        $this->flushHeaders();

        return (string) $p['slug'];
    }

    public function test_p2_a_local_and_an_external_listing_with_the_same_name_get_different_public_addresses_in_either_order(): void
    {
        // the external provider registers first: the later local listing is the one that gets a suffix
        $this->assertSame('grace-hospital', $this->live('GRACE')->public_slug);
        $localSlug = $this->liveLocal('Grace Hospital', 'Local One');
        $this->assertNotSame('grace-hospital', $localSlug);
        $this->assertStringStartsWith('grace-hospital-', $localSlug);

        // the local one registers first: the later external provider is the one that gets a suffix
        $this->assertSame('alpha-clinic', $this->liveLocal('Alpha Clinic', 'Local Two'));
        $r = $this->publishProfile('ALPHA', ['display_name' => 'Alpha Clinic'])->assertOk();
        $this->assertSame('alpha-clinic-2', $r->json('public_slug'));
        $this->flushHeaders();
    }

    public function test_p6_the_public_list_never_shows_the_same_address_twice_and_each_address_opens_its_own_listing(): void
    {
        $this->live('GRACE');
        $localSlug = $this->liveLocal('Grace Hospital', 'Local One');

        $list = $this->getJson('/api/v1/public/facilities')->assertOk();
        $slugs = array_column($list->json('data'), 'slug');
        $this->assertSame(2, $list->json('meta.total'));
        $this->assertSame($slugs, array_values(array_unique($slugs)), 'No public address appears twice in the list.');
        $this->assertEqualsCanonicalizing(['grace-hospital', $localSlug], $slugs);
        $this->assertSame(2, array_sum(array_map(fn ($c) => $c === 'Grace Hospital' ? 1 : 0, array_column($list->json('data'), 'display_name'))), 'Two different providers may share a name, never an address.');

        foreach ($slugs as $slug) {
            $this->getJson("/api/v1/public/facilities/{$slug}")->assertOk()->assertJsonPath('data.slug', $slug);
        }
        // the one-per-source rule holds in the data too
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('provider_public_profiles')->join('marketplace_profiles', 'marketplace_profiles.slug', '=', 'provider_public_profiles.public_slug')->count());
    }

    // ---------------------------------------------------------------- P3: what may be published

    public function test_p3_unknown_and_forbidden_fields_are_refused_never_stored(): void
    {
        $this->publishProfile('GRACE', ['is_verified' => true])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed')->assertJsonPath('error.details.unknown.0', 'is_verified');
        $this->publishProfile('GRACE', ['patient_count' => 4])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->publishProfile('GRACE', ['bank_account' => '0123456789'])->assertStatus(422)->assertJsonPath('error.code', 'field_not_publishable');
        $this->putAs($this->tokenA, 'provider/profiles/GRACE', $this->profileBody(['opening_hours' => ['mon' => '08:00', 'patient' => 'x']]))->assertStatus(422);
        $this->assertSame(0, ProviderPublicProfile::query()->count());
    }

    public function test_p3_profile_fields_are_validated_against_the_public_lists(): void
    {
        $this->publishProfile('GRACE', ['state' => 'Atlantis'])->assertStatus(422);
        $this->publishProfile('GRACE', ['facility_type' => 'casino'])->assertStatus(422);
        $this->publishProfile('GRACE', ['version' => 0])->assertStatus(422);
        $this->publishProfile('bad id!', [])->assertStatus(422);
        $this->putAs($this->tokenA, 'provider/profiles/'.str_repeat('a', 65), $this->profileBody())->assertStatus(422);
        $this->publishProfile('GRACE', ['website' => 'javascript:alert(1)'])->assertStatus(422);
    }

    public function test_p3_items_by_kind_with_their_own_fields(): void
    {
        $this->live();
        $this->putAs($this->tokenA, 'provider/items/service/CONSULT', $this->item())->assertOk()->assertJsonPath('outcome', 'applied');
        $this->putAs($this->tokenA, 'provider/items/lab_test/FBC', $this->item(['name' => 'Full blood count', 'category' => 'laboratory', 'specimen' => 'Blood', 'turnaround_hours' => 4]))->assertOk();
        $this->putAs($this->tokenA, 'provider/items/department/OPD', ['profile_external_id' => 'GRACE', 'version' => 1, 'name' => 'Outpatients', 'phone' => '08031112222', 'hours' => 'Mon-Fri 8 to 5'])->assertOk();
        $this->putAs($this->tokenA, 'provider/items/insurer/EHI', ['profile_external_id' => 'GRACE', 'version' => 1, 'name' => 'Example Health Insurance'])->assertOk();

        $this->putAs($this->tokenA, 'provider/items/service/X', $this->item(['specimen' => 'Blood']))->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');      // a lab field on a service
        $this->putAs($this->tokenA, 'provider/items/spaceship/X', $this->item())->assertStatus(422);
        $this->putAs($this->tokenA, 'provider/items/service/X', $this->item(['profile_external_id' => 'NOPE']))->assertNotFound()->assertJsonPath('error.code', 'unknown_profile');
        $this->putAs($this->tokenA, 'provider/items/service/X', $this->item(['category' => 'weapons']))->assertStatus(422);
        $this->putAs($this->tokenA, 'provider/items/service/X', $this->item(['price_from_minor' => -5]))->assertStatus(422);

        $detail = $this->getJson('/api/v1/public/facilities/grace-hospital')->assertOk()->json('data');
        $this->assertSame(['Full blood count', 'General consultation'], array_column($detail['services'], 'name'));
        $this->assertSame('Outpatients', $detail['departments'][0]['name']);
        $this->assertSame('NGN', $detail['services'][0]['currency']);
    }

    public function test_p3_a_doctor_is_published_only_with_consent_and_never_with_a_licence_number(): void
    {
        $this->live();
        $doc = ['profile_external_id' => 'GRACE', 'version' => 1, 'full_name' => 'Ngozi Eze', 'title' => 'Dr', 'specialty' => 'Paediatrics', 'bio' => 'Twelve years', 'languages' => ['English', 'Igbo'], 'years_experience' => 12, 'licence_body' => 'MDCN'];
        $this->putAs($this->tokenA, 'provider/items/doctor/D1', $doc)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');                       // consent_recorded missing
        $this->putAs($this->tokenA, 'provider/items/doctor/D1', $doc + ['consent_recorded' => false])->assertStatus(422)->assertJsonPath('error.code', 'consent_required');
        $this->putAs($this->tokenA, 'provider/items/doctor/D1', $doc + ['consent_recorded' => true, 'licence_number' => 'MDCN/12345'])->assertStatus(422)->assertJsonPath('error.code', 'field_not_publishable');
        $this->putAs($this->tokenA, 'provider/items/doctor/D1', $doc + ['consent_recorded' => true])->assertOk();

        $res = $this->getJson('/api/v1/public/facilities/grace-hospital')->assertOk();
        $this->assertSame('Ngozi Eze', $res->json('data.providers.0.full_name'));
        $this->assertSame('MDCN', $res->json('data.providers.0.licence_body'));
        $this->assertStringNotContainsString('MDCN/12345', $res->getContent());
        $this->assertStringNotContainsString('consent', $res->getContent());
    }

    public function test_p3_a_batch_reports_each_item_and_one_bad_item_does_not_stop_the_rest(): void
    {
        $this->live();
        $items = [
            ['kind' => 'service', 'external_id' => 'A'] + $this->item(['name' => 'Service A']),
            ['kind' => 'service', 'external_id' => 'B'] + $this->item(['name' => 'Service B', 'category' => 'weapons']),
            ['kind' => 'doctor', 'external_id' => 'C', 'profile_external_id' => 'GRACE', 'version' => 1, 'full_name' => 'X Y', 'specialty' => 'Surgery', 'consent_recorded' => false],
            ['kind' => 'service', 'external_id' => 'D'] + $this->item(['name' => 'Service D']),
        ];
        $res = $this->asClient($this->tokenA, $this->idem())->postJson('/integration/v1/provider/items:batch', $items)->assertStatus(207);
        $this->assertSame(['applied', 'error', 'error', 'applied'], array_column($res->json('results'), 'outcome'));
        $this->assertSame('consent_required', $res->json('results.2.error.code'));
        $this->assertSame(['Service A', 'Service D'], array_column($this->getJson('/api/v1/public/facilities/grace-hospital')->json('data.services'), 'name'));
        $this->asClient($this->tokenA, $this->idem())->postJson('/integration/v1/provider/items:batch', array_fill(0, 101, $items[0]))->assertStatus(422);
        $this->asClient($this->tokenA, $this->idem())->postJson('/integration/v1/provider/items:batch', [])->assertStatus(422);
    }

    public function test_p3_items_have_versions_and_can_be_withdrawn(): void
    {
        $this->live();
        $this->putAs($this->tokenA, 'provider/items/service/S', $this->item(['version' => 3, 'name' => 'Three']))->assertJsonPath('outcome', 'applied');
        $this->putAs($this->tokenA, 'provider/items/service/S', $this->item(['version' => 2, 'name' => 'Two']))->assertJsonPath('outcome', 'stale');
        $this->putAs($this->tokenA, 'provider/items/service/S', $this->item(['version' => 3, 'name' => 'Three again']))->assertJsonPath('outcome', 'unchanged');
        $this->assertSame('Three', $this->getJson('/api/v1/public/facilities/grace-hospital')->json('data.services.0.name'));
        $this->asClient($this->tokenA, $this->idem())->deleteJson('/integration/v1/provider/items/service/S?profile_external_id=GRACE')->assertOk();
        $this->assertSame([], $this->getJson('/api/v1/public/facilities/grace-hospital')->json('data.services'));
        $this->asClient($this->tokenA, $this->idem())->deleteJson('/integration/v1/provider/items/service/NOPE?profile_external_id=GRACE')->assertNotFound();
    }

    public function test_p3_each_publication_endpoint_needs_its_own_scope(): void
    {
        $this->live();
        [$c, $secret] = $this->makeConnection($this->makeOrg('Scoped Org', 'professional'), 'pull_connector', ['events:read']);
        $t = $this->tokenFor($c, $secret);
        $this->putAs($t, 'provider/profiles/X', $this->profileBody())->assertStatus(403)->assertJsonPath('error.code', 'invalid_scope');
        $this->putAs($t, 'provider/items/service/X', $this->item())->assertStatus(403);
        $this->putAs($t, 'provider/availability', [])->assertStatus(403);
    }

    // ---------------------------------------------------------------- P4: availability hints

    private function availabilityBody(array $extra = []): array
    {
        return array_merge(['profile_external_id' => 'GRACE', 'as_of' => now()->subMinutes(5)->toIso8601String(), 'granularity' => 'window', 'targets' => [['kind' => 'service', 'external_id' => 'CONSULT',
            'days' => [['date' => now()->addDay()->format('Y-m-d'), 'windows' => [['from' => '09:00', 'to' => '12:00', 'open' => 6], ['from' => '14:00', 'to' => '16:00', 'open' => 0]]]]]]], $extra);
    }

    public function test_p4_a_hint_is_shown_as_a_hint_with_its_time_and_never_leaks_counts(): void
    {
        $this->live();
        $this->putAs($this->tokenA, 'provider/items/service/CONSULT', $this->item())->assertOk();
        $this->putAs($this->tokenA, 'provider/availability', $this->availabilityBody())->assertOk()->assertJsonPath('applied', 1);
        $res = $this->getJson('/api/v1/public/facilities/grace-hospital')->assertOk();
        $a = $res->json('data.services.0.availability');
        $this->assertSame('hint', $a['status']);
        $this->assertNotEmpty($a['as_of']);
        $this->assertStringContainsString('guide', $a['notice']);
        $this->assertTrue($a['days'][0]['windows'][0]['has_capacity']);
        $this->assertFalse($a['days'][0]['windows'][1]['has_capacity']);
        $this->assertStringNotContainsString('"open"', $res->getContent(), 'Only whether there is room, never how many places.');
    }

    public function test_p4_day_granularity_collapses_to_whether_the_day_has_room(): void
    {
        $this->live();
        $this->putAs($this->tokenA, 'provider/items/service/CONSULT', $this->item())->assertOk();
        $body = $this->availabilityBody(['granularity' => 'day']);
        $body['targets'][0]['days'] = [['date' => now()->addDay()->format('Y-m-d'), 'open' => 3], ['date' => now()->addDays(2)->format('Y-m-d'), 'open' => 0]];
        $this->putAs($this->tokenA, 'provider/availability', $body)->assertOk();
        $days = $this->getJson('/api/v1/public/facilities/grace-hospital')->json('data.services.0.availability.days');
        $this->assertSame([true, false], array_column($days, 'has_capacity'));
        $this->assertArrayNotHasKey('windows', $days[0]);
    }

    public function test_p4_an_old_hint_becomes_ask_the_hospital(): void
    {
        $this->live();
        $this->putAs($this->tokenA, 'provider/items/service/CONSULT', $this->item())->assertOk();
        $this->putAs($this->tokenA, 'provider/availability', $this->availabilityBody())->assertOk();
        $this->travel(7)->hours();
        $a = $this->getJson('/api/v1/public/facilities/grace-hospital')->json('data.services.0.availability');
        $this->assertSame('ask_the_hospital', $a['status']);
        $this->assertArrayNotHasKey('days', $a);
    }

    public function test_p4_bad_availability_is_refused_and_unknown_targets_are_reported(): void
    {
        $this->live();
        $this->putAs($this->tokenA, 'provider/items/service/CONSULT', $this->item())->assertOk();
        $this->putAs($this->tokenA, 'provider/availability', $this->availabilityBody(['granularity' => 'minute']))->assertStatus(422);
        $this->putAs($this->tokenA, 'provider/availability', $this->availabilityBody(['as_of' => now()->addDay()->toIso8601String()]))->assertStatus(422)->assertJsonPath('error.code', 'clock_skew');
        $this->putAs($this->tokenA, 'provider/availability', $this->availabilityBody(['extra' => 1]))->assertStatus(422);
        $body = $this->availabilityBody();
        $body['targets'][] = ['kind' => 'service', 'external_id' => 'GHOST', 'days' => [['date' => now()->addDay()->format('Y-m-d'), 'open' => 1]]];
        $this->putAs($this->tokenA, 'provider/availability', $body)->assertOk()->assertJsonPath('applied', 1)->assertJsonPath('unknown_targets.0', 'service:GHOST');
    }

    // ---------------------------------------------------------------- P5: tenancy

    public function test_p5_a_connection_can_touch_only_its_own_publications(): void
    {
        $this->live();
        $this->putAs($this->tokenA, 'provider/items/service/S', $this->item())->assertOk();
        // B has no profile called GRACE, even though A does.
        $this->putAs($this->tokenB, 'provider/items/service/S', $this->item())->assertNotFound()->assertJsonPath('error.code', 'unknown_profile');
        $this->asClient($this->tokenB, $this->idem())->deleteJson('/integration/v1/provider/profiles/GRACE')->assertNotFound();
        $this->putAs($this->tokenB, 'provider/availability', $this->availabilityBody())->assertNotFound();
        $this->assertSame('published', ProviderPublicProfile::query()->firstOrFail()->status);
        // The same external id on two connections is two different profiles.
        $this->publishProfile('GRACE', ['display_name' => 'City Clinic', 'version' => 1], $this->tokenB)->assertOk();
        $this->assertSame(2, ProviderPublicProfile::query()->count());
    }

    // ---------------------------------------------------------------- P6: the public API

    public function test_p6_external_providers_appear_in_search_with_the_same_shape_as_local_ones(): void
    {
        $this->live('GRACE', true);
        $this->putAs($this->tokenA, 'provider/items/lab_test/FBC', $this->item(['name' => 'Full blood count', 'category' => 'laboratory']))->assertOk();

        $list = $this->getJson('/api/v1/public/facilities')->assertOk();
        $this->assertSame(1, $list->json('meta.total'));
        $keys = array_keys($list->json('data.0'));
        sort($keys);
        $this->assertSame(['accepts_booking_requests', 'city', 'consultation_from_minor', 'display_name', 'emergency_services', 'facility_type', 'insurers_accepted', 'lga', 'online_booking', 'opening_hours', 'phone', 'service_count', 'service_names', 'slug', 'state', 'summary', 'verified'], $keys);
        $this->getJson('/api/v1/public/facilities?state=Lagos&type=hospital&verified=1&emergency=1&service_category=laboratory&q=blood&insurer=Example%20Health%20Insurance')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/public/facilities?state=Kano')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/public/facilities?service_category=imaging')->assertOk()->assertJsonPath('meta.total', 0);

        $svc = $this->getJson('/api/v1/public/services?q=blood')->assertOk();
        $this->assertSame('Full blood count', $svc->json('data.0.service.name'));
        $this->assertSame('grace-hospital', $svc->json('data.0.facility.slug'));
        $this->assertTrue($svc->json('data.0.facility.accepts_booking_requests'));
        $this->getJson('/api/v1/public/services?category=laboratory')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_p6_local_and_external_listings_are_one_ordered_paged_list(): void
    {
        $manager = $this->member($this->makeOrg('Local Org', 'professional'), 'Facility Manager');
        $local = \App\Modules\Platform\Models\Organization::query()->where('name', 'Local Org')->firstOrFail();
        $facility = $this->makeFacility($local, 'L1');
        $manager = $this->member($local, 'Facility Manager', [$facility->id]);
        $p = $this->actingAsMember($manager, $local)->putJson("/api/v1/facilities/{$facility->id}/marketplace-profile", ['display_name' => 'Alpha Local Clinic', 'facility_type' => 'clinic', 'summary' => 'A small clinic', 'description' => 'Full description.', 'state' => 'Lagos', 'lga' => 'Ikeja', 'city' => 'Ikeja', 'address_line' => '2 Allen Avenue', 'phone' => '+234 803 000 0000'])->assertSuccessful()->json('data');
        $this->postJson("/api/v1/marketplace-profiles/{$p['id']}/services", ['name' => 'Consult', 'category' => 'consultation'])->assertCreated();
        $this->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertOk();
        $this->actingAsMember($this->platformUser('platform_admin'))->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve'])->assertOk();
        $this->flushHeaders();
        $this->live('GRACE');

        $all = $this->getJson('/api/v1/public/facilities')->assertOk();
        $this->assertSame(['Alpha Local Clinic', 'Grace Hospital'], array_column($all->json('data'), 'display_name'));
        $this->assertSame(2, $all->json('meta.total'));
        $page2 = $this->getJson('/api/v1/public/facilities?per_page=1&page=2')->assertOk();
        $this->assertSame(['Grace Hospital'], array_column($page2->json('data'), 'display_name'));
        $this->assertSame(2, $page2->json('meta.total'));
    }

    public function test_p6_public_responses_expose_no_internal_identifiers(): void
    {
        $this->live('GRACE', true);
        $this->putAs($this->tokenA, 'provider/items/service/S', $this->item())->assertOk();
        foreach (['/api/v1/public/facilities', '/api/v1/public/facilities/grace-hospital', '/api/v1/public/services?q=consult'] as $url) {
            $body = $this->getJson($url)->assertOk()->getContent();
            foreach ([$this->orgA->id, $this->ca->id, $this->ca->client_id, 'connection_id', 'organization_id', 'external_id', 'profile_id'] as $secret) {
                $this->assertStringNotContainsString($secret, $body, "$url leaked $secret");
            }
        }
    }

    public function test_p6_suspending_or_revoking_the_connection_removes_its_listing_and_reinstating_brings_it_back(): void
    {
        $this->live();
        $registry = app(ConnectionRegistry::class);
        $registry->suspend($this->ca, 'Under investigation');
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertNotFound();
        $this->assertSame(0, $this->getJson('/api/v1/public/facilities')->json('meta.total'));
        $registry->reinstate($this->ca->refresh());
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertOk();
        $registry->revoke($this->ca->refresh());
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertNotFound();
    }

    public function test_p6_a_hospital_that_goes_silent_stays_listed_but_stops_taking_online_requests(): void
    {
        $this->live();
        $this->assertTrue($this->getJson('/api/v1/public/facilities/grace-hospital')->json('data.accepts_booking_requests'));
        $this->ca->forceFill(['status' => 'offline'])->save();
        $this->assertFalse($this->getJson('/api/v1/public/facilities/grace-hospital')->assertOk()->json('data.accepts_booking_requests'));
        $this->assertFalse($this->getJson('/api/v1/public/facilities')->json('data.0.accepts_booking_requests'));
    }

    public function test_p6_a_provider_can_opt_out_of_online_requests(): void
    {
        $this->publishProfile('GRACE', ['accepts_booking_requests' => false])->assertOk();
        $id = ProviderPublicProfile::query()->value('id');
        $this->approve($id)->assertOk();
        $this->assertFalse($this->getJson('/api/v1/public/facilities/grace-hospital')->json('data.accepts_booking_requests'));
    }

    public function test_p6_a_suspended_organization_disappears_from_the_public(): void
    {
        $this->live();
        $this->orgA->forceFill(['status' => 'suspended'])->save();
        $this->getJson('/api/v1/public/facilities/grace-hospital')->assertNotFound();
    }

    // ---------------------------------------------------------------- finding doctors, and suggestions

    /** @return array<string, mixed> */
    private function doctor(string $name, string $specialty): array
    {
        return ['profile_external_id' => 'GRACE', 'version' => 1, 'full_name' => $name, 'title' => 'Dr', 'specialty' => $specialty, 'languages' => ['English'], 'years_experience' => 12, 'licence_body' => 'MDCN', 'consent_recorded' => true];
    }

    /** A published local listing with one doctor who agreed to be listed and one who did not. */
    private function localListingWithDoctors(): string
    {
        $org = $this->makeOrg('Local Org', 'professional');
        $facility = $this->makeFacility($org, 'L1');
        $manager = $this->member($org, 'Facility Manager', [$facility->id]);
        $p = $this->actingAsMember($manager, $org)->putJson("/api/v1/facilities/{$facility->id}/marketplace-profile", ['display_name' => 'Alpha Local Clinic', 'facility_type' => 'clinic', 'summary' => 'A small clinic', 'description' => 'Full description.', 'state' => 'Kano', 'lga' => 'Nassarawa', 'city' => 'Kano', 'address_line' => '2 Allen Avenue', 'phone' => '+234 803 000 0000'])->assertSuccessful()->json('data');
        $this->postJson("/api/v1/marketplace-profiles/{$p['id']}/services", ['name' => 'Blood pressure check', 'category' => 'consultation'])->assertCreated();
        $this->postJson("/api/v1/marketplace-profiles/{$p['id']}/providers", ['full_name' => 'Ada Obi', 'title' => 'Dr', 'specialty' => 'Cardiology', 'consent_recorded' => true])->assertCreated();
        \App\Modules\Marketplace\Models\MarketplaceProvider::withoutGlobalScopes()->insert(['id' => (string) \Illuminate\Support\Str::ulid(), 'organization_id' => $org->id, 'profile_id' => $p['id'], 'full_name' => 'No Consent Given', 'specialty' => 'Cardiology', 'consent_recorded' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertOk();
        $this->actingAsMember($this->platformUser('platform_admin'))->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve'])->assertOk();
        $this->flushHeaders();

        return $org->id;
    }

    public function test_doctors_from_both_sources_form_one_list_with_only_public_fields(): void
    {
        $org = $this->localListingWithDoctors();
        $this->live('GRACE', true);
        $this->putAs($this->tokenA, 'provider/items/doctor/D1', $this->doctor('Ngozi Eze', 'Paediatrics'))->assertOk();
        $this->flushHeaders();
        $names = fn (array $q = []) => array_map(fn ($r) => $r['doctor']['full_name'], $this->getJson('/api/v1/public/doctors?'.http_build_query($q))->assertOk()->json('data'));

        $all = $this->getJson('/api/v1/public/doctors')->assertOk();
        $this->assertSame(['Ada Obi', 'Ngozi Eze'], $names(), 'Someone who did not agree is never listed.');
        $this->assertSame(2, $all->json('meta.total'));
        $this->assertSame(['Cardiology', 'Paediatrics'], $all->json('meta.specialties'));
        foreach ($all->json('data') as $row) {
            $keys = [array_keys($row['doctor']), array_keys($row['facility'])];
            sort($keys[0]);
            sort($keys[1]);
            $this->assertSame([['bio', 'full_name', 'id', 'languages', 'licence_body', 'specialty', 'title', 'years_experience'], ['accepts_booking_requests', 'city', 'display_name', 'online_booking', 'slug', 'state', 'verified']], $keys);
        }
        foreach ([$org, $this->orgA->id, $this->ca->id, 'consent', 'organization_id', 'profile_id', 'membership_id'] as $secret) {
            $this->assertStringNotContainsString($secret, $all->getContent());
        }

        $this->assertSame(['Ngozi Eze'], $names(['q' => 'dr. ngozi']), 'The title people type is not part of the name.');
        $this->assertSame(['Ngozi Eze'], $names(['q' => 'PAEDIATRICS']), 'Capital letters do not matter, in the JSON field either.');
        $this->assertSame(['Ada Obi'], $names(['q' => 'cardio']));
        $this->assertSame(['Ngozi Eze'], $names(['specialty' => 'paediatrics']));
        $this->assertSame(['Ada Obi'], $names(['state' => 'Kano']));
        $this->assertSame(['Ngozi Eze'], $names(['verified' => 1]));
        $this->assertSame(['Ngozi Eze'], $names(['per_page' => 1, 'page' => 2]));
        $this->assertSame([], $names(['q' => '%%']), 'LIKE wildcards are escaped.');
        $this->getJson('/api/v1/public/doctors?state=California')->assertStatus(422);

        $this->ca->forceFill(['status' => 'suspended'])->save();
        $this->assertSame(['Ada Obi'], $names(), 'Doctors go when their hospital does.');
    }

    public function test_suggestions_cover_every_kind_and_only_what_is_listed(): void
    {
        $this->localListingWithDoctors();
        $this->live('GRACE', true);
        $this->putAs($this->tokenA, 'provider/items/doctor/D1', $this->doctor('Ngozi Eze', 'Paediatrics'))->assertOk();
        $this->putAs($this->tokenA, 'provider/items/lab_test/FBC', $this->item(['name' => 'Full blood count', 'category' => 'laboratory']))->assertOk();
        $this->flushHeaders();
        $suggest = fn (string $q, string $more = '') => $this->getJson('/api/v1/public/suggest?q='.urlencode($q).$more)->assertOk()->json('data');

        $this->assertSame([['slug' => 'grace-hospital', 'name' => 'Grace Hospital', 'facility_type' => 'hospital', 'city' => 'Ikeja', 'state' => 'Lagos', 'verified' => true]], $suggest('grace')['facilities']);
        $this->assertSame(['Blood pressure check', 'Full blood count'], array_column($suggest('blood')['services'], 'name'));
        $this->assertSame(['Full blood count'], array_column($suggest('blood', '&state=Lagos')['services'], 'name'));
        $this->assertSame([['name' => 'Ngozi Eze', 'title' => 'Dr', 'specialty' => 'Paediatrics', 'facility' => 'Grace Hospital', 'slug' => 'grace-hospital']], $suggest('dr ngozi')['doctors']);
        $this->assertSame(['Cardiology'], $suggest('cardio')['specialties']);
        $this->assertSame([['city' => null, 'state' => 'Kano'], ['city' => 'Kano', 'state' => 'Kano']], $suggest('kano')['locations']);
        $this->assertSame([], $suggest('no consent')['doctors']);
        $this->assertSame(['facilities' => [], 'doctors' => [], 'specialties' => [], 'services' => [], 'medicines' => [], 'locations' => []], $suggest('%%'));
        $this->getJson('/api/v1/public/suggest?q=a')->assertStatus(422);

        $this->assertSame(['Example Health Insurance'], $this->getJson('/api/v1/public/insurers')->assertOk()->json('data'));

        $this->ca->forceFill(['status' => 'revoked'])->save();
        $this->assertSame([], $suggest('grace')['facilities']);
        $this->assertSame([], $this->getJson('/api/v1/public/insurers')->json('data'));
    }

    public function test_only_a_reachable_hospital_counts_as_bookable_online(): void
    {
        $this->live('GRACE');
        $total = fn () => $this->getJson('/api/v1/public/facilities?bookable=1')->assertOk()->json('meta.total');
        $this->assertSame(1, $total());
        $this->ca->forceFill(['status' => 'offline'])->save();
        $this->assertSame(0, $total());
    }

    public function test_services_can_be_limited_and_ordered_by_their_listed_price(): void
    {
        $this->live('GRACE');
        foreach ([['A', 'Scan A', 900000], ['B', 'Scan B', 200000], ['C', 'Scan C', null]] as [$id, $name, $price]) {
            $this->putAs($this->tokenA, "provider/items/diagnostic/$id", $this->item(['name' => $name, 'category' => 'imaging', 'price_from_minor' => $price]))->assertOk();
        }
        $this->flushHeaders();
        $names = fn (string $q) => array_map(fn ($r) => $r['service']['name'], $this->getJson('/api/v1/public/services?category=imaging'.$q)->assertOk()->json('data'));
        $this->assertSame(['Scan A', 'Scan B', 'Scan C'], $names(''));
        $this->assertSame(['Scan B', 'Scan A', 'Scan C'], $names('&sort=price'), 'Those without a price come last.');
        $this->assertSame(['Scan B'], $names('&max_price_minor=500000'), 'One without a listed price is not promised to be under the limit.');
    }
}
