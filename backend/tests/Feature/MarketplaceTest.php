<?php

namespace Tests\Feature;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

class MarketplaceTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $manager;      // Facility Manager at F1: holds marketplace.manage

    private $manager2;     // Facility Manager at F2

    private $platform;

    private $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);   // MarketplaceThrottleTest covers the limiters
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Market Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1', 'Internal Name Of F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->manager = $this->member($this->org, 'Facility Manager', [$this->f1->id]);
        $this->manager2 = $this->member($this->org, 'Facility Manager', [$this->f2->id]);
        $this->platform = $this->platformUser('platform_admin');
        $this->patient = $this->makePatient($this->org, $this->f1, ['first_name' => 'Zainabu', 'last_name' => 'Quxlington']);
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function profileBody(array $extra = []): array
    {
        return array_merge(['display_name' => 'Grace Specialist Hospital', 'facility_type' => 'hospital', 'summary' => 'A 60-bed hospital in Ikeja', 'description' => 'Full description.',
            'state' => 'Lagos', 'lga' => 'Ikeja', 'city' => 'Ikeja', 'address_line' => '12 Allen Avenue', 'phone' => '+234 803 000 0000', 'emergency_services' => true,
            'insurers_accepted' => ['Acme HMO'], 'latitude' => 6.6018, 'longitude' => 3.3515], $extra);
    }

    /** Creates a profile for $facility, adds a service, submits and has the platform approve it. Returns the profile as the facility sees it. */
    private function publish($facility = null, $user = null, array $extra = [], string $service = 'General consultation', bool $verified = false): array
    {
        $facility ??= $this->f1;
        $user ??= $this->manager;
        $p = $this->as($user)->putJson("/api/v1/facilities/{$facility->id}/marketplace-profile", $this->profileBody($extra))->assertSuccessful()->json('data');
        $this->as($user)->postJson("/api/v1/marketplace-profiles/{$p['id']}/services", ['name' => $service, 'category' => 'consultation', 'price_from_minor' => 500000])->assertCreated();
        $this->as($user)->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertOk();
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve', 'verified' => $verified])->assertOk();

        return $p;
    }

    private function book(string $slug, array $extra = [])
    {
        return $this->postJson("/api/v1/public/facilities/{$slug}/booking-requests", array_merge([
            'name' => 'Chidi Okeke', 'phone' => '0803 123 4567', 'preferred_date' => now()->addDays(3)->format('Y-m-d'), 'preferred_window' => 'morning', 'consent' => true, 'note' => 'Follow-up visit',
        ], $extra));
    }

    // ------------------------------------------------------------ listing lifecycle

    public function test_a_listing_is_invisible_until_complete_submitted_and_approved_by_the_platform(): void
    {
        $p = $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody())->assertCreated()->assertJsonPath('data.status', 'draft')->json('data');
        $slug = $p['slug'];
        $this->assertSame('grace-specialist-hospital', $slug);
        $this->getJson("/api/v1/public/facilities/{$slug}")->assertNotFound();

        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertStatus(422)->assertJsonPath('error.code', 'profile_incomplete')->assertJsonPath('error.details.missing.0', 'at_least_one_service');
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/services", ['name' => 'Consultation', 'category' => 'consultation'])->assertCreated();
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertOk()->assertJsonPath('data.status', 'pending_review');
        $this->getJson("/api/v1/public/facilities/{$slug}")->assertNotFound();

        // Only platform staff with the permission can decide; the facility cannot approve itself.
        $this->as($this->manager)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve'])->assertForbidden();
        $support = $this->platformUser('support_admin');
        $this->actingAsMember($support)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve'])->assertForbidden();
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'reject'])->assertStatus(422)->assertJsonPath('error.code', 'note_required');
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'reject', 'note' => 'Please add your licence number to the description'])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->as($this->manager)->getJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile")->assertOk()->assertJsonPath('data.review_note', 'Please add your licence number to the description');

        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertOk();
        $this->assertCount(1, $this->actingAsMember($this->platform)->getJson('/api/v1/platform/marketplace/profiles')->assertOk()->json('data'));
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve', 'verified' => true])->assertOk()->assertJsonPath('data.status', 'published');
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve'])->assertStatus(409);
        $this->getJson("/api/v1/public/facilities/{$slug}")->assertOk()->assertJsonPath('data.verified', true)->assertJsonPath('data.services.0.name', 'Consultation');
        $this->assertNotNull(AuditLog::query()->where('action', 'marketplace.profile.approve')->first());
    }

    public function test_the_public_api_never_exposes_internal_or_patient_data(): void
    {
        $this->publish(null, null, [], 'General consultation', true);
        $enc = $this->as($this->member($this->org, 'Doctor', [$this->f1->id]))->postJson('/api/v1/encounters', ['patient_id' => $this->patient->id, 'facility_id' => $this->f1->id])->assertCreated();
        $this->book('grace-specialist-hospital', ['name' => 'Secret Requester Name', 'phone' => '08031234567'])->assertCreated();

        $list = $this->getJson('/api/v1/public/facilities')->assertOk();
        $show = $this->getJson('/api/v1/public/facilities/grace-specialist-hospital')->assertOk();
        foreach ([$list->getContent(), $show->getContent(), $this->getJson('/api/v1/public/meta')->getContent()] as $body) {
            foreach (['organization_id', 'facility_id', $this->org->id, $this->f1->id, $this->f2->id, $this->patient->id, 'mrn', 'Zainabu', 'Quxlington', 'Internal Name Of F1',
                'Secret Requester Name', '0803 123 4567', '08031234567', 'phone_hash', 'licence_number', 'member_number', 'patient'] as $needle) {
                $this->assertStringNotContainsString((string) $needle, $body, "public response leaked '{$needle}'");
            }
        }
        // Responses are built from allow-lists: the exact key sets are part of the contract.
        $this->assertSame(['accepts_booking_requests', 'city', 'consultation_from_minor', 'display_name', 'emergency_services', 'facility_type', 'insurers_accepted', 'lga', 'online_booking', 'opening_hours', 'phone', 'service_count', 'service_names', 'slug', 'state', 'summary', 'verified'], $this->sortedKeys($list->json('data.0')));
        $this->assertSame(['accepts_booking_requests', 'address_line', 'city', 'description', 'display_name', 'email', 'emergency_services', 'facility_type', 'insurers_accepted', 'latitude', 'lga', 'longitude', 'online_booking', 'opening_hours', 'phone', 'providers', 'services', 'slug', 'state', 'summary', 'verified', 'website'], $this->sortedKeys($show->json('data')));
    }

    private function sortedKeys(array $a): array
    {
        $k = array_keys($a);
        sort($k);

        return $k;
    }

    public function test_search_filters_pagination_and_wildcard_safety(): void
    {
        $this->publish($this->f1, $this->manager, [], 'General consultation', true);
        $this->publish($this->f2, $this->manager2, ['display_name' => 'Kano Eye Clinic', 'facility_type' => 'clinic', 'state' => 'Kano', 'city' => 'Nassarawa', 'lga' => 'Nassarawa', 'emergency_services' => false, 'insurers_accepted' => []], 'Cataract surgery');
        $hidden = $this->makeFacility($this->org, 'F3');
        $this->as($this->member($this->org, 'Facility Manager', [$hidden->id]))->putJson("/api/v1/facilities/{$hidden->id}/marketplace-profile", $this->profileBody(['display_name' => 'Draft Only Clinic']))->assertCreated();

        $names = fn (array $q = []) => array_column($this->getJson('/api/v1/public/facilities?'.http_build_query($q))->assertOk()->json('data'), 'display_name');
        $this->assertSame(['Grace Specialist Hospital', 'Kano Eye Clinic'], $names(), 'Verified first; the draft never appears.');
        $this->assertSame(['Kano Eye Clinic'], $names(['state' => 'Kano']));
        $this->assertSame(['Grace Specialist Hospital'], $names(['type' => 'hospital']));
        $this->assertSame(['Grace Specialist Hospital'], $names(['emergency' => 1]));
        $this->assertSame(['Grace Specialist Hospital'], $names(['verified' => 1]));
        $this->assertSame(['Grace Specialist Hospital'], $names(['insurer' => 'Acme HMO']));
        $this->assertSame(['Kano Eye Clinic'], $names(['q' => 'cataract']));
        $this->assertSame(['Kano Eye Clinic'], $names(['q' => 'nassarawa']));
        $this->assertSame(['Grace Specialist Hospital'], $names(['q' => 'lagos']), 'A state is a search term too.');
        MarketplaceProfile::withoutGlobalScopes()->where('display_name', 'Kano Eye Clinic')->update(['accepts_booking_requests' => false]);
        $this->assertSame(['Grace Specialist Hospital'], $names(['bookable' => 1]));
        MarketplaceProfile::withoutGlobalScopes()->where('display_name', 'Kano Eye Clinic')->update(['online_booking' => true]);
        $this->assertSame(['Grace Specialist Hospital', 'Kano Eye Clinic'], $names(['bookable' => 1]), 'Set times count as bookable.');
        $card = $this->getJson('/api/v1/public/facilities?q=cataract')->json('data.0');
        $this->assertSame([['Cataract surgery'], 1, 500000], [$card['service_names'], $card['service_count'], $card['consultation_from_minor']]);
        $this->assertSame(['Kano Eye Clinic'], $names(['service_category' => 'consultation', 'state' => 'Kano']));
        $this->assertSame([], $names(['q' => '%']), 'LIKE wildcards are escaped.');
        $this->assertSame([], $names(['q' => '_']));
        $page = $this->getJson('/api/v1/public/facilities?per_page=1&page=2')->assertOk();
        $this->assertSame(['Kano Eye Clinic'], array_column($page->json('data'), 'display_name'));
        $this->assertSame(2, $page->json('meta.total'));
        $this->getJson('/api/v1/public/facilities?state=California')->assertStatus(422);        // Nigeria only
        $this->getJson('/api/v1/public/facilities?per_page=500')->assertStatus(422);
    }

    public function test_withdrawn_suspended_renamed_or_unsubscribed_listings_disappear(): void
    {
        $p = $this->publish();
        $show = fn () => $this->getJson('/api/v1/public/facilities/'.$p['slug'])->status();
        $this->assertSame(200, $show());

        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/unpublish")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->assertSame(404, $show());
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertOk();
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve'])->assertOk();
        $this->assertSame(200, $show());

        // Changing the name of an approved listing sends it back to review (and clears verification).
        $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody(['display_name' => 'Totally Different Name Hospital']))->assertOk()->assertJsonPath('data.status', 'pending_review')->assertJsonPath('data.slug', $p['slug']);
        $this->assertSame(404, $show());
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve'])->assertOk();

        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'suspend', 'note' => 'Complaint under investigation'])->assertOk();
        $this->assertSame(404, $show());
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/unpublish")->assertStatus(409);
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'reinstate'])->assertOk();
        $this->assertSame(200, $show());

        // The organization stops subscribing to the module: its listing goes dark without anyone touching it.
        DB::table('organization_modules')->where('organization_id', $this->org->id)->whereIn('module_id', DB::table('modules')->where('code', 'marketplace')->pluck('id'))->delete();
        $this->assertSame(404, $show());
        $this->assertSame([], $this->getJson('/api/v1/public/facilities')->json('data'));
    }

    public function test_doctors_are_listed_only_with_their_consent_and_without_licence_numbers(): void
    {
        $p = $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody())->json('data');
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/providers", ['full_name' => 'Ada Obi', 'specialty' => 'Paediatrics'])->assertStatus(422);
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/providers", ['full_name' => 'Ada Obi', 'specialty' => 'Paediatrics', 'consent_recorded' => false])->assertStatus(422);
        $d = $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/providers", ['full_name' => 'Ada Obi', 'title' => 'Dr', 'specialty' => 'Paediatrics', 'licence_body' => 'MDCN', 'languages' => ['English', 'Igbo'], 'years_experience' => 12, 'consent_recorded' => true])->assertCreated()->json('data');
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/services", ['name' => 'Consultation', 'category' => 'consultation'])->assertCreated();
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertOk();
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve'])->assertOk();

        $providers = $this->getJson("/api/v1/public/facilities/{$p['slug']}")->json('data.providers');
        $this->assertSame(['Ada Obi'], array_column($providers, 'full_name'));
        $this->assertSame(['bio', 'full_name', 'id', 'languages', 'licence_body', 'specialty', 'title', 'years_experience'], $this->sortedKeys($providers[0]));
        $this->as($this->manager)->patchJson("/api/v1/marketplace-profiles/{$p['id']}/providers/{$d['id']}", ['is_active' => false])->assertOk();
        $this->assertSame([], $this->getJson("/api/v1/public/facilities/{$p['slug']}")->json('data.providers'));
    }

    public function test_only_marketplace_managers_at_the_facility_can_edit_a_listing(): void
    {
        $this->as($this->member($this->org, 'Doctor', [$this->f1->id]))->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody())->assertForbidden();
        $this->as($this->manager2)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody())->assertNotFound();
        $p = $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody())->json('data');
        $this->as($this->manager2)->postJson("/api/v1/marketplace-profiles/{$p['id']}/services", ['name' => 'X', 'category' => 'other'])->assertNotFound();
        $this->as($this->manager2)->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertNotFound();

        foreach ([['state' => 'California'], ['latitude' => 51.5], ['longitude' => -0.12], ['facility_type' => 'spa'], ['phone' => 'call me'], ['website' => 'javascript:alert(1)']] as $bad) {
            $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody($bad))->assertStatus(422);
        }
        $b = $this->makeOrg('Other Market Org', 'professional');
        $bf = $this->makeFacility($b, 'B1');
        $bm = $this->member($b, 'Facility Manager', [$bf->id]);
        $this->actingAsMember($bm, $b)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody())->assertStatus(404);
        $this->actingAsMember($bm, $b)->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertNotFound();
        $starter = $this->makeOrg('Starter Market', 'starter');
        $sf = $this->makeFacility($starter, 'S1');
        $this->assertNotSame(200, $this->actingAsMember($this->member($starter, 'Facility Manager', [$sf->id]), $starter)->getJson("/api/v1/facilities/{$sf->id}/marketplace-profile")->status());
    }

    // ------------------------------------------------------------ booking requests

    public function test_a_member_of_the_public_can_request_a_booking_and_track_it(): void
    {
        $p = $this->publish();
        $res = $this->book($p['slug'], ['phone' => '+234 803 123 4567'])->assertCreated();
        $ref = $res->json('data.reference');
        $this->assertMatchesRegularExpression('/^BK-[A-Z0-9]{8}$/', $ref);
        $this->assertStringContainsString('not a confirmed appointment', $res->json('data.message'));
        $this->assertSame(0, DB::table('appointments')->count(), 'A request creates no appointment.');
        $this->assertSame(1, DB::table('patients')->count(), 'A request creates no patient (the one patient is the fixture).');
        $raw = DB::table('booking_requests')->first();
        foreach ([$raw->requester_name, $raw->phone, (string) $raw->note] as $col) {
            $this->assertStringNotContainsString('Chidi', $col);
            $this->assertStringNotContainsString('0803', $col);
            $this->assertStringNotContainsString('Follow-up', $col);
        }

        foreach (['08031234567', '+2348031234567', '0803 123 4567', '234 803 123 4567'] as $phone) {
            $this->postJson('/api/v1/public/booking-requests/lookup', ['reference' => $ref, 'phone' => $phone])->assertOk()->assertJsonPath('data.status', 'new')->assertJsonPath('data.facility', 'Grace Specialist Hospital');
        }
        $this->postJson('/api/v1/public/booking-requests/lookup', ['reference' => $ref, 'phone' => '08039999999'])->assertNotFound();
        $this->postJson('/api/v1/public/booking-requests/lookup', ['reference' => 'BK-NOSUCHREF', 'phone' => '08031234567'])->assertNotFound();
        $this->postJson('/api/v1/public/booking-requests/lookup', ['reference' => $ref, 'phone' => 'abc'])->assertNotFound();
        $this->getJson("/api/v1/public/booking-requests/lookup?reference={$ref}&phone=08031234567")->assertStatus(405);   // never in a URL
    }

    public function test_booking_input_is_validated_and_abuse_is_refused(): void
    {
        $p = $this->publish();
        $s = $p['slug'];
        $this->book($s, ['phone' => '12345'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_phone');
        $this->book($s, ['phone' => '+44 7911 123456'])->assertStatus(422);      // Nigeria only
        $this->book($s, ['phone' => '08031234567', 'consent' => false])->assertStatus(422);
        $this->book($s, ['consent' => null])->assertStatus(422);
        $this->book($s, ['company' => 'Acme Spam Ltd'])->assertCreated();          // honeypot: looks like success, stores nothing
        $this->book($s, ['preferred_date' => now()->subDay()->format('Y-m-d')])->assertStatus(422);
        $this->book($s, ['preferred_date' => now()->addDays(90)->format('Y-m-d')])->assertStatus(422);
        $this->book($s, ['preferred_window' => 'midnight'])->assertStatus(422);
        $this->book($s, ['note' => str_repeat('x', 301)])->assertStatus(422);
        $this->book($s, ['name' => 'X'])->assertStatus(422);
        $this->book('no-such-facility')->assertNotFound();
        $this->assertSame(0, DB::table('booking_requests')->count());

        $this->book($s, ['provider_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertStatus(422)->assertJsonPath('error.code', 'provider_not_found');
        $this->book($s, ['service_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertStatus(422)->assertJsonPath('error.code', 'service_not_found');
        // A doctor or service of ANOTHER facility is not accepted either.
        $other = $this->publish($this->f2, $this->manager2, ['display_name' => 'Other Hospital'], 'Other service');
        $otherService = $this->getJson("/api/v1/public/facilities/{$other['slug']}")->json('data.services.0.id');
        $this->book($s, ['service_id' => $otherService])->assertStatus(422);
        $this->book($s, ['service_id' => $this->getJson("/api/v1/public/facilities/{$s}")->json('data.services.0.id')])->assertCreated();

        // The fourth request from one number to one facility in a day is refused.
        $this->book($s)->assertCreated();
        $this->book($s)->assertCreated();
        $this->book($s)->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
        $this->book($s, ['phone' => '08055555555'])->assertCreated();            // a different number is fine

        $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody(['accepts_booking_requests' => false]))->assertOk();
        $this->book($s, ['phone' => '08066666666'])->assertStatus(422)->assertJsonPath('error.code', 'not_accepting');
    }

    public function test_facility_staff_answer_requests_within_their_facility_only(): void
    {
        $p = $this->publish();
        $ref = $this->book($p['slug'])->json('data.reference');
        $row = $this->as($this->manager)->getJson('/api/v1/marketplace/booking-requests?status=new')->assertOk()->json('data.0');
        $this->assertSame('Chidi Okeke', $row['requester_name']);
        $this->assertArrayNotHasKey('phone_hash', $row);
        $this->assertSame([], $this->as($this->manager2)->getJson('/api/v1/marketplace/booking-requests')->json('data'));
        $this->as($this->manager2)->postJson("/api/v1/marketplace/booking-requests/{$row['id']}/decision", ['decision' => 'decline'])->assertNotFound();
        $this->as($this->member($this->org, 'Doctor', [$this->f1->id]))->getJson('/api/v1/marketplace/booking-requests')->assertForbidden();

        $this->as($this->manager)->postJson("/api/v1/marketplace/booking-requests/{$row['id']}/decision", ['decision' => 'confirm'])->assertStatus(422);
        $when = now()->addDays(4)->setTime(10, 0);
        $this->as($this->manager)->postJson("/api/v1/marketplace/booking-requests/{$row['id']}/decision", ['decision' => 'confirm', 'confirmed_for' => $when->toIso8601String(), 'note' => 'See you then'])->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->as($this->manager)->postJson("/api/v1/marketplace/booking-requests/{$row['id']}/decision", ['decision' => 'decline'])->assertStatus(409)->assertJsonPath('error.code', 'already_decided');
        $this->postJson('/api/v1/public/booking-requests/lookup', ['reference' => $ref, 'phone' => '08031234567'])->assertOk()->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.confirmed_for', $when->copy()->utc()->toIso8601String());
        $this->assertNotNull(AuditLog::query()->where('action', 'booking_request.confirmed')->first());
        $this->assertStringNotContainsString('Chidi', (string) AuditLog::query()->where('action', 'booking_request.confirmed')->value('changes'));

        $second = $this->book($p['slug'], ['phone' => '08077777777'])->json('data.reference');
        $id = $this->as($this->manager)->getJson('/api/v1/marketplace/booking-requests?status=new')->json('data.0.id');
        $this->as($this->manager)->postJson("/api/v1/marketplace/booking-requests/{$id}/decision", ['decision' => 'decline', 'note' => 'Fully booked that week'])->assertOk();
        $this->postJson('/api/v1/public/booking-requests/lookup', ['reference' => $second, 'phone' => '08077777777'])->assertOk()->assertJsonPath('data.status', 'declined')->assertJsonPath('data.message', 'Fully booked that week');
    }

    public function test_stale_requests_expire_and_old_personal_details_are_erased(): void
    {
        $p = $this->publish();
        $ref = $this->book($p['slug'])->json('data.reference');
        $old = $this->book($p['slug'], ['phone' => '08044444444'])->json('data.reference');
        DB::table('booking_requests')->where('reference', $old)->update(['created_at' => now()->subDays(20), 'updated_at' => now()->subDays(20)]);

        Artisan::call('marketplace:maintain-requests');
        $this->assertSame('expired', DB::table('booking_requests')->where('reference', $old)->value('status'));
        $this->assertSame('new', DB::table('booking_requests')->where('reference', $ref)->value('status'));
        $this->assertNull(DB::table('booking_requests')->where('reference', $old)->value('purged_at'), 'Expired just now: kept for the retention period.');

        DB::table('booking_requests')->where('reference', $old)->update(['updated_at' => now()->subDays(100)]);
        Artisan::call('marketplace:maintain-requests');
        $row = DB::table('booking_requests')->where('reference', $old)->first();
        $this->assertNotNull($row->purged_at);
        $this->assertSame(str_repeat('0', 64), $row->phone_hash);
        $this->assertSame('[removed]', \Illuminate\Support\Facades\Crypt::decryptString($row->requester_name));
        $this->postJson('/api/v1/public/booking-requests/lookup', ['reference' => $old, 'phone' => '08044444444'])->assertNotFound();
        $this->assertNull(DB::table('booking_requests')->where('reference', $ref)->value('purged_at'), 'Open requests are never erased.');
    }

    // ------------------------------------------------------------ independent-review regressions

    public function test_the_verified_badge_cannot_survive_identity_or_contact_changes_in_any_state(): void
    {
        $p = $this->publish(null, null, [], 'General consultation', true);
        $this->assertTrue($this->getJson("/api/v1/public/facilities/{$p['slug']}")->json('data.verified'));

        // Contact details changed on a live listing: stays live, loses the badge until the platform checks again.
        $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody(['phone' => '08099999999']))->assertOk()->assertJsonPath('data.verified', false)->assertJsonPath('data.status', 'published');
        $this->assertFalse($this->getJson("/api/v1/public/facilities/{$p['slug']}")->json('data.verified'));
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'suspend', 'note' => 'Checking a complaint'])->assertOk();
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'reinstate'])->assertOk();

        // Withdraw, rename while in draft, resubmit: the old verification must not carry over to the new name.
        $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody(['phone' => '08099999999']))->assertOk();
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'suspend', 'note' => 'Re-check'])->assertOk();
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'reinstate'])->assertOk();
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'suspend', 'note' => 'again'])->assertOk();
        $this->assertSame('suspended', DB::table('marketplace_profiles')->where('id', $p['id'])->value('status'));
        DB::table('marketplace_profiles')->where('id', $p['id'])->update(['status' => 'draft', 'verified' => true]);
        $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody(['display_name' => 'Reddington Hospital']))->assertOk()->assertJsonPath('data.verified', false);
        DB::table('marketplace_profiles')->where('id', $p['id'])->update(['verified' => true]);
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/submit")->assertOk()->assertJsonPath('data.verified', false);
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'approve'])->assertOk()->assertJsonPath('data.verified', false);
    }

    public function test_a_closed_facility_or_suspended_listing_takes_no_requests(): void
    {
        $p = $this->publish();
        $this->book($p['slug'])->assertCreated();
        $id = $this->as($this->manager)->getJson('/api/v1/marketplace/booking-requests')->json('data.0.id');
        DB::table('facilities')->where('id', $this->f1->id)->update(['status' => 'inactive']);
        $this->getJson("/api/v1/public/facilities/{$p['slug']}")->assertNotFound();
        $this->book($p['slug'], ['phone' => '08055555555'])->assertNotFound();
        DB::table('facilities')->where('id', $this->f1->id)->update(['status' => 'active']);

        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$p['id']}/review", ['action' => 'suspend', 'note' => 'Under review'])->assertOk();
        $this->as($this->manager)->postJson("/api/v1/marketplace/booking-requests/{$id}/decision", ['decision' => 'confirm', 'confirmed_for' => now()->addDays(3)->toIso8601String()])->assertStatus(409)->assertJsonPath('error.code', 'listing_not_active');
        $this->as($this->manager)->postJson("/api/v1/marketplace/booking-requests/{$id}/decision", ['decision' => 'decline', 'note' => 'Sorry'])->assertOk();   // declining is always allowed
    }

    public function test_a_flood_cannot_bury_a_facility_and_requests_can_be_paged(): void
    {
        config(['salora.marketplace.max_requests_per_facility_per_day' => 3]);
        $p = $this->publish();
        foreach (['08011111111', '08022222222', '08033333333'] as $phone) {
            $this->book($p['slug'], ['phone' => $phone])->assertCreated();
        }
        $this->book($p['slug'], ['phone' => '08044444444'])->assertStatus(429)->assertJsonPath('error.code', 'facility_busy');
        $first = $this->as($this->manager)->getJson('/api/v1/marketplace/booking-requests?limit=2')->json('data');
        $this->assertCount(2, $first);
        $next = $this->as($this->manager)->getJson('/api/v1/marketplace/booking-requests?limit=2&before='.$first[1]['id'])->json('data');
        $this->assertCount(1, $next);
    }

    public function test_confirmed_future_appointments_keep_their_details_and_providers_can_be_removed(): void
    {
        $p = $this->publish();
        $this->book($p['slug'])->assertCreated();
        $id = $this->as($this->manager)->getJson('/api/v1/marketplace/booking-requests')->json('data.0.id');
        $this->as($this->manager)->postJson("/api/v1/marketplace/booking-requests/{$id}/decision", ['decision' => 'confirm', 'confirmed_for' => now()->addDays(200)->toIso8601String(), 'note' => 'Bring your card, Chidi'])->assertOk();
        DB::table('booking_requests')->update(['updated_at' => now()->subDays(100)]);
        Artisan::call('marketplace:maintain-requests');
        $this->assertNull(DB::table('booking_requests')->value('purged_at'), 'The appointment is still ahead: details are kept.');
        DB::table('booking_requests')->update(['confirmed_for' => now()->subDays(100)]);
        Artisan::call('marketplace:maintain-requests');
        $row = DB::table('booking_requests')->first();
        $this->assertNotNull($row->purged_at);
        $this->assertNull($row->decision_note, 'Staff notes can hold personal details too.');

        $d = $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$p['id']}/providers", ['full_name' => 'Ada Obi', 'specialty' => 'Paediatrics', 'consent_recorded' => true])->assertCreated()->json('data.id');
        $this->as($this->manager)->deleteJson("/api/v1/marketplace-profiles/{$p['id']}/providers/{$d}")->assertNoContent();
        $this->assertSame(0, DB::table('marketplace_providers')->count());
        $this->as($this->manager2)->deleteJson("/api/v1/marketplace-profiles/{$p['id']}/providers/{$d}")->assertNotFound();
    }

    public function test_websites_must_be_http_and_the_insurer_filter_rejects_odd_input(): void
    {
        $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody(['website' => 'ftp://files.example.com']))->assertStatus(422);
        $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", $this->profileBody(['website' => 'https://grace.example.ng']))->assertCreated();
        $this->getJson('/api/v1/public/facilities?insurer='.urlencode("\xFF\xFE"))->assertStatus(422);
        $this->getJson('/api/v1/public/facilities?insurer='.urlencode('{"a":1}'))->assertStatus(422);
    }

    // ------------------------------------------------------------ self-service rescheduling

    public function test_a_requester_can_move_their_request_and_staff_are_told_and_the_requester_is_texted_the_answer(): void
    {
        $p = $this->publish();
        $ref = $this->book($p['slug'])->json('data.reference');
        $id = $this->as($this->manager)->getJson('/api/v1/marketplace/booking-requests')->json('data.0.id');
        $this->as($this->manager)->postJson("/api/v1/marketplace/booking-requests/{$id}/decision", ['decision' => 'confirm', 'confirmed_for' => now()->addDays(3)->setTime(9, 0)->toIso8601String()])->assertOk();
        $sms = \App\Modules\Communication\Models\OutboundMessage::withoutGlobalScopes()->where('kind', 'booking_decision')->first();
        $this->assertSame('queued', $sms->status);
        $this->assertStringNotContainsString('Follow-up visit', $sms->body, 'The note about the visit is not texted.');
        $this->assertStringContainsString($ref, $sms->body);

        $new = now()->addDays(6)->format('Y-m-d');
        $body = ['reference' => $ref, 'phone' => '0803 123 4567', 'preferred_date' => $new, 'preferred_window' => 'afternoon'];
        $this->postJson('/api/v1/public/booking-requests/reschedule', ['phone' => '08031111111'] + $body)->assertNotFound();   // wrong number looks like "no such request"
        $this->postJson('/api/v1/public/booking-requests/reschedule', ['preferred_date' => now()->subDay()->format('Y-m-d')] + $body)->assertStatus(422);
        $r = $this->postJson('/api/v1/public/booking-requests/reschedule', $body)->assertOk()->json('data');
        $this->assertSame(['new', $new, 1], [$r['status'], $r['preferred_date'], $r['changes_left']]);
        $this->assertNull($this->postJson('/api/v1/public/booking-requests/lookup', ['reference' => $ref, 'phone' => '0803 123 4567'])->json('data.confirmed_for'), 'The earlier offer is withdrawn.');
        $this->assertTrue(DB::table('user_notifications')->where('user_id', $this->manager->id)->where('kind', 'booking_rescheduled')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'booking_request.rescheduled_by_visitor')->exists());

        $this->postJson('/api/v1/public/booking-requests/reschedule', $body)->assertOk();
        $this->postJson('/api/v1/public/booking-requests/reschedule', $body)->assertStatus(422)->assertJsonPath('error.code', 'reschedule_limit');

        // a declined request cannot be moved
        $ref2 = $this->book($p['slug'], ['phone' => '08055555555'])->json('data.reference');
        $id2 = $this->as($this->manager)->getJson('/api/v1/marketplace/booking-requests?status=new')->json('data.0.id');
        $this->as($this->manager)->postJson("/api/v1/marketplace/booking-requests/{$id2}/decision", ['decision' => 'decline', 'note' => 'Fully booked'])->assertOk();
        $this->postJson('/api/v1/public/booking-requests/reschedule', ['reference' => $ref2, 'phone' => '08055555555'] + array_slice($body, 2))->assertStatus(409)->assertJsonPath('error.code', 'not_reschedulable');
        $this->assertSame(2, DB::table('outbound_messages')->where('kind', 'booking_decision')->count());
    }
}
