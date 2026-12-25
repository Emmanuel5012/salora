<?php

namespace Tests\Feature;

use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Pharmacy\Models\Medication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesTenants;
use Tests\TestCase;

/** Phase 9: medicine availability (opt-in, coarse, copied) and service/test discovery. */
class MarketplaceServicesTest extends TestCase
{
    use MakesTenants, RefreshDatabase;

    private $org;

    private $f1;

    private $f2;

    private $manager;

    private $manager2;

    private $pharmacist;

    private $platform;

    private string $shelf;

    private string $profile;

    private string $slug;

    private string $para;

    private string $morphine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seedReferenceData();
        $this->org = $this->makeOrg('Pharma Org', 'professional');
        $this->f1 = $this->makeFacility($this->org, 'F1');
        $this->f2 = $this->makeFacility($this->org, 'F2');
        $this->manager = $this->member($this->org, 'Facility Manager', [$this->f1->id]);
        $this->manager2 = $this->member($this->org, 'Facility Manager', [$this->f2->id]);
        $this->pharmacist = $this->member($this->org, 'Pharmacist', [$this->f1->id]);
        $this->platform = $this->platformUser('platform_admin');

        $this->shelf = $this->as($this->pharmacist)->postJson('/api/v1/stock-locations', ['facility_id' => $this->f1->id, 'name' => 'Dispensary', 'type' => 'pharmacy'])->json('data.id');
        $this->para = $this->as($this->pharmacist)->postJson('/api/v1/medications', ['code' => 'PARA500', 'generic_name' => 'Paracetamol', 'form' => 'tablet', 'strength' => '500 mg', 'requires_prescription' => false, 'sale_price_minor' => 9999])->assertCreated()->json('data.id');
        $this->morphine = $this->as($this->pharmacist)->postJson('/api/v1/medications', ['code' => 'MOR10', 'generic_name' => 'Morphine', 'form' => 'injection', 'strength' => '10 mg/mL', 'is_controlled' => true])->assertCreated()->json('data.id');

        $p = $this->as($this->manager)->putJson("/api/v1/facilities/{$this->f1->id}/marketplace-profile", ['display_name' => 'Wellness Pharmacy', 'facility_type' => 'pharmacy', 'summary' => 'Neighbourhood pharmacy and lab',
            'state' => 'Lagos', 'city' => 'Yaba', 'phone' => '08030000000'])->assertCreated()->json('data');
        $this->profile = $p['id'];
        $this->slug = $p['slug'];
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$this->profile}/services", ['name' => 'Malaria rapid test', 'category' => 'laboratory', 'price_from_minor' => 250000, 'prep_instructions' => 'No fasting needed', 'turnaround_hours' => 1])->assertCreated();
        $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$this->profile}/submit")->assertOk();
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$this->profile}/review", ['action' => 'approve'])->assertOk();
    }

    private function as($user)
    {
        return $this->actingAsMember($user, $this->org);
    }

    private function stock(string $medicationId, string $qty, string $expiry = '+1 year', string $batch = 'B1'): void
    {
        $this->inTenant($this->org, function () use ($medicationId, $qty, $expiry, $batch) {
            $item = InventoryItem::query()->findOrFail(Medication::query()->findOrFail($medicationId)->inventory_item_id);
            $b = InventoryBatch::query()->firstOrCreate(['item_id' => $item->id, 'batch_number' => $batch], ['expiry_date' => now()->modify($expiry)->format('Y-m-d')]);
            app(InventoryService::class)->receive($item, StockLocation::query()->findOrFail($this->shelf), $qty, $b, 'opening', $this->pharmacist);
        });
    }

    private function list(string $medicationId = null)
    {
        return $this->as($this->manager)->postJson("/api/v1/marketplace-profiles/{$this->profile}/medicines", ['medication_id' => $medicationId ?? $this->para]);
    }

    private function search(array $q): array
    {
        return $this->getJson('/api/v1/public/medicines?'.http_build_query($q))->assertOk()->json();
    }

    public function test_availability_is_a_coarse_status_copied_from_stock(): void
    {
        $this->assertSame('out', $this->list()->assertCreated()->assertJsonPath('data.public_name', 'Paracetamol 500 mg')->json('data.status'));
        $this->inTenant($this->org, fn () => InventoryItem::query()->whereKey(Medication::query()->findOrFail($this->para)->inventory_item_id)->firstOrFail()->update(['reorder_level' => '20']));
        $this->stock($this->para, '15');
        Artisan::call('marketplace:refresh-availability');
        $this->assertSame('low', DB::table('marketplace_medicines')->value('status'), 'Some stock, at or below the reorder level.');
        $this->stock($this->para, '30', '+1 year', 'B2');
        Artisan::call('marketplace:refresh-availability');
        $this->assertSame('in_stock', DB::table('marketplace_medicines')->value('status'));

        // Expired stock does not count.
        DB::table('inventory_batches')->update(['expiry_date' => now()->subDay()->format('Y-m-d')]);
        Artisan::call('marketplace:refresh-availability');
        $this->assertSame('out', DB::table('marketplace_medicines')->value('status'));
        $this->assertNotNull(DB::table('marketplace_medicines')->value('checked_at'));
    }

    public function test_only_non_controlled_formulary_medicines_can_be_listed_once_and_only_by_the_owning_facility(): void
    {
        $this->list($this->morphine)->assertStatus(422);
        $this->list()->assertCreated();
        $this->list()->assertStatus(422);
        $this->list('01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertStatus(422);
        $this->as($this->manager2)->postJson("/api/v1/marketplace-profiles/{$this->profile}/medicines", ['medication_id' => $this->para])->assertNotFound();
        $this->as($this->manager2)->getJson("/api/v1/marketplace-profiles/{$this->profile}/medicines")->assertNotFound();
        $this->as($this->member($this->org, 'Doctor', [$this->f1->id]))->getJson("/api/v1/marketplace-profiles/{$this->profile}/medicines")->assertForbidden();

        $b = $this->makeOrg('Other Pharma', 'professional');
        $bf = $this->makeFacility($b, 'B1');
        $bm = $this->member($b, 'Facility Manager', [$bf->id]);
        $this->actingAsMember($bm, $b)->postJson("/api/v1/marketplace-profiles/{$this->profile}/medicines", ['medication_id' => $this->para])->assertNotFound();
        $bp = $this->actingAsMember($bm, $b)->putJson("/api/v1/facilities/{$bf->id}/marketplace-profile", ['display_name' => 'Other Pharmacy', 'facility_type' => 'pharmacy', 'state' => 'Kano', 'city' => 'Kano'])->json('data.id');
        $this->actingAsMember($bm, $b)->postJson("/api/v1/marketplace-profiles/{$bp}/medicines", ['medication_id' => $this->para])->assertStatus(422);   // another organization's medicine
    }

    public function test_the_public_sees_status_and_the_pharmacy_but_never_quantities_prices_or_internal_ids(): void
    {
        $this->stock($this->para, '500');
        $this->list()->assertCreated();
        $res = $this->search(['q' => 'parace']);
        $this->assertSame(1, $res['meta']['total']);
        $row = $res['data'][0];
        $this->assertSame('in_stock', $row['availability']);
        $this->assertSame('Paracetamol 500 mg', $row['medicine']);
        $this->assertFalse($row['requires_prescription']);
        $this->assertSame(['as_of', 'availability', 'facility', 'medicine', 'requires_prescription'], $this->keys($row));
        $this->assertSame(['city', 'display_name', 'phone', 'slug', 'state', 'verified'], $this->keys($row['facility']));
        $this->assertStringContainsString('call the pharmacy', $res['meta']['notice']);

        $body = json_encode($res);
        foreach (['500', '9999', 'sale_price', 'quantity', 'batch', 'medication_id', 'inventory', $this->org->id, $this->f1->id, $this->para, 'organization_id', 'facility_id'] as $needle) {
            $this->assertStringNotContainsString((string) $needle, str_replace('Paracetamol 500 mg', '', $body), "leaked '{$needle}'");
        }
        $this->assertSame(1, $this->search(['q' => 'parace', 'state' => 'Lagos'])['meta']['total']);
        $this->assertSame(0, $this->search(['q' => 'parace', 'state' => 'Kano'])['meta']['total']);
        $this->assertSame(0, $this->search(['q' => '%%'])['meta']['total']);
        $this->getJson('/api/v1/public/medicines?q=p')->assertStatus(422);
        $this->getJson('/api/v1/public/medicines')->assertStatus(422);
    }

    public function test_out_of_stock_can_be_filtered_and_unlisted_or_unpublished_pharmacies_disappear(): void
    {
        $this->list()->assertCreated();
        $this->assertSame('out', $this->search(['q' => 'parace'])['data'][0]['availability']);
        $this->assertSame(0, $this->search(['q' => 'parace', 'in_stock' => 1])['meta']['total']);
        $this->stock($this->para, '40');
        Artisan::call('marketplace:refresh-availability');
        $this->assertSame(1, $this->search(['q' => 'parace', 'in_stock' => 1])['meta']['total']);

        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$this->profile}/review", ['action' => 'suspend', 'note' => 'Review'])->assertOk();
        $this->assertSame(0, $this->search(['q' => 'parace'])['meta']['total']);
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$this->profile}/review", ['action' => 'reinstate'])->assertOk();
        $this->assertSame(1, $this->search(['q' => 'parace'])['meta']['total']);

        $id = $this->as($this->manager)->getJson("/api/v1/marketplace-profiles/{$this->profile}/medicines")->json('data.0.id');
        $this->as($this->manager)->deleteJson("/api/v1/marketplace-profiles/{$this->profile}/medicines/{$id}")->assertNoContent();
        $this->assertSame(0, $this->search(['q' => 'parace'])['meta']['total']);
        // An unknown status (never refreshed) is not shown.
        DB::table('marketplace_medicines')->insert(['id' => '01ARZ3NDEKTSV4RRFFQ69G5FA1', 'organization_id' => $this->org->id, 'profile_id' => $this->profile, 'medication_id' => $this->para, 'public_name' => 'Paracetamol 500 mg', 'requires_prescription' => false, 'status' => 'unknown']);
        $this->assertSame(0, $this->search(['q' => 'parace'])['meta']['total']);
    }

    public function test_services_and_tests_can_be_found_across_facilities_and_booked(): void
    {
        $res = $this->getJson('/api/v1/public/services?category=laboratory')->assertOk()->json();
        $this->assertSame(1, $res['meta']['total']);
        $row = $res['data'][0];
        $this->assertSame('Malaria rapid test', $row['service']['name']);
        $this->assertSame('No fasting needed', $row['service']['prep_instructions']);
        $this->assertSame(1, $row['service']['turnaround_hours']);
        $this->assertSame(['accepts_booking_requests', 'city', 'display_name', 'online_booking', 'slug', 'state', 'verified'], $this->keys($row['facility']));
        $this->assertStringNotContainsString($this->org->id, json_encode($res));
        $this->assertSame(1, $this->getJson('/api/v1/public/services?q=malaria&state=Lagos')->json('meta.total'));
        $this->assertSame(0, $this->getJson('/api/v1/public/services?q=malaria&state=Kano')->json('meta.total'));
        $this->getJson('/api/v1/public/services')->assertStatus(422);
        $this->getJson('/api/v1/public/services?category=teleportation')->assertStatus(422);

        // The lab test is booked through the normal booking request, naming the service.
        $this->postJson("/api/v1/public/facilities/{$this->slug}/booking-requests", ['name' => 'Chidi Okeke', 'phone' => '08031234567', 'service_id' => $row['service']['id'],
            'preferred_date' => now()->addDays(2)->format('Y-m-d'), 'preferred_window' => 'morning', 'consent' => true])->assertCreated();
        $this->assertSame($row['service']['id'], $this->as($this->manager)->getJson('/api/v1/marketplace/booking-requests')->json('data.0.service_id'));

        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$this->profile}/review", ['action' => 'suspend', 'note' => 'Review'])->assertOk();
        $this->assertSame(0, $this->getJson('/api/v1/public/services?category=laboratory')->json('meta.total'));
    }

    public function test_telemedicine_and_ambulance_are_contracts_only_and_have_no_public_routes(): void
    {
        $this->assertTrue(interface_exists(\App\Modules\Marketplace\Contracts\TeleconsultationProvider::class));
        $this->assertTrue(interface_exists(\App\Modules\Marketplace\Contracts\AmbulanceDispatchProvider::class));
        $this->assertNotSame(200, $this->postJson('/api/v1/public/ambulance-requests', [])->status());
        $this->assertNotSame(200, $this->getJson('/api/v1/public/teleconsultations')->status());
        $this->assertSame([], array_filter(get_declared_classes(), fn ($c) => is_subclass_of($c, \App\Modules\Marketplace\Contracts\AmbulanceDispatchProvider::class) || is_subclass_of($c, \App\Modules\Marketplace\Contracts\TeleconsultationProvider::class)));
    }

    public function test_the_prescription_flag_and_name_follow_the_formulary_and_withdrawn_medicines_vanish(): void
    {
        $this->stock($this->para, '100');
        $this->list()->assertCreated();
        $this->assertFalse($this->search(['q' => 'parace'])['data'][0]['requires_prescription']);

        $this->as($this->pharmacist)->patchJson("/api/v1/medications/{$this->para}", ['requires_prescription' => true])->assertOk();
        Artisan::call('marketplace:refresh-availability');
        $this->assertTrue($this->search(['q' => 'parace'])['data'][0]['requires_prescription'], 'A safety flag must never stay stale on a public page.');

        $this->as($this->pharmacist)->patchJson("/api/v1/medications/{$this->para}", ['is_active' => false])->assertOk();
        Artisan::call('marketplace:refresh-availability');
        $this->assertSame(0, $this->search(['q' => 'parace'])['meta']['total']);
        $this->assertSame('unknown', DB::table('marketplace_medicines')->value('status'));
    }

    public function test_one_failing_profile_does_not_stop_the_refresh_for_others(): void
    {
        $this->list()->assertCreated();
        $second = $this->makeOrg('Second Org', 'professional');
        $sf = $this->makeFacility($second, 'X1');
        $sm = $this->member($second, 'Facility Manager', [$sf->id]);
        $sp = $this->member($second, 'Pharmacist', [$sf->id]);
        $med = $this->actingAsMember($sp, $second)->postJson('/api/v1/medications', ['code' => 'IBU400', 'generic_name' => 'Ibuprofen', 'form' => 'tablet', 'strength' => '400 mg', 'requires_prescription' => false])->assertCreated()->json('data.id');
        $bp = $this->actingAsMember($sm, $second)->putJson("/api/v1/facilities/{$sf->id}/marketplace-profile", ['display_name' => 'Second Pharmacy', 'facility_type' => 'pharmacy', 'summary' => 'x', 'state' => 'Kano', 'city' => 'Kano', 'phone' => '08030000001'])->json('data.id');
        $this->actingAsMember($sm, $second)->postJson("/api/v1/marketplace-profiles/{$bp}/services", ['name' => 'Consult', 'category' => 'consultation'])->assertCreated();
        $this->actingAsMember($sm, $second)->postJson("/api/v1/marketplace-profiles/{$bp}/submit")->assertOk();
        $this->actingAsMember($this->platform)->postJson("/api/v1/platform/marketplace/profiles/{$bp}/review", ['action' => 'approve'])->assertOk();
        DB::table('marketplace_medicines')->insert(['id' => '01ARZ3NDEKTSV4RRFFQ69G5FA2', 'organization_id' => $second->id, 'profile_id' => $bp, 'medication_id' => $med, 'public_name' => 'Ibuprofen 400 mg', 'requires_prescription' => false, 'status' => 'unknown']);

        // The refresh for the FIRST pharmacy throws; the second must still be refreshed.
        $this->app->bind(\App\Modules\Marketplace\Services\MedicineAvailabilityService::class, fn ($app) => new class($app->make(\App\Support\Tenancy\TenantContext::class)) extends \App\Modules\Marketplace\Services\MedicineAvailabilityService {
            public function refreshProfile(\App\Modules\Marketplace\Models\MarketplaceProfile $profile): int
            {
                if ($profile->display_name === 'Wellness Pharmacy') {
                    throw new \RuntimeException('boom');
                }

                return parent::refreshProfile($profile);
            }
        });
        $this->withoutExceptionHandling();
        $this->assertSame(1, app(\App\Modules\Marketplace\Services\MedicineAvailabilityService::class)->refreshAll());
        $this->assertSame('out', DB::table('marketplace_medicines')->where('profile_id', $bp)->value('status'));
    }
    private function keys(array $a): array
    {
        $k = array_keys($a);
        sort($k);

        return $k;
    }

    public function test_a_medicine_is_suggested_by_name_without_saying_who_has_it(): void
    {
        $this->assertSame([], $this->getJson('/api/v1/public/suggest?q=parace')->assertOk()->json('data.medicines'), 'Not until a pharmacy lists it.');
        $this->stock($this->para, '500');
        $this->list()->assertCreated();
        $this->assertSame(['Paracetamol 500 mg'], $this->getJson('/api/v1/public/suggest?q=parace')->assertOk()->json('data.medicines'));
    }
}
