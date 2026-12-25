<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Identity\Services\RoleTemplateSync;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Finance\Models\BillableService;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Operations\Models\Bed;
use App\Modules\Marketplace\Models\MarketplaceMedicine;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\Marketplace\Models\MarketplaceProvider;
use App\Modules\Marketplace\Models\MarketplaceService as ServiceListing;
use App\Modules\Marketplace\Services\MarketplaceService as MarketplaceListingService;
use App\Modules\Marketplace\Services\MedicineAvailabilityService;
use App\Modules\Pharmacy\Models\Medication;
use App\Modules\Pharmacy\Models\MedicationIngredient;
use App\Modules\Operations\Models\Ward;
use App\Modules\Patients\Services\PatientService;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Services\OrganizationProvisioner;
use App\Modules\Scheduling\Models\DoctorSchedule;
use App\Modules\Scheduling\Services\SlotGenerator;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates ONE clearly labelled demonstration organization for evaluation and training. Everything is fake (invented names,
 * a reserved example domain) and the organization name starts with "DEMO". Passwords are generated per run and printed once;
 * nothing is hardcoded. Refuses to run in production unless explicitly allowed.
 */
class SeedDemo extends Command
{
    protected $signature = 'salora:seed-demo {--allow-production : run even when APP_ENV=production}';

    protected $description = 'Create a labelled DEMO organization with sample staff, patients, beds, prices, a stocked dispensary and published marketplace listings.';

    public const ROLES = ['Organization Owner', 'Hospital Administrator', 'Doctor', 'Nurse', 'Pharmacist', 'Cashier', 'Accountant', 'Human Resources Officer', 'Receptionist', 'Laboratory Scientist'];

    public function handle(TenantContext $tenant, OrganizationProvisioner $provisioner, PatientService $patients): int
    {
        if (app()->environment('production') && ! $this->option('allow-production')) {
            $this->error('Refusing to create demo data in production. Pass --allow-production if you really mean it (for a separate demo tenant).');

            return self::FAILURE;
        }
        if (Organization::query()->where('name', 'like', 'DEMO %')->exists()) {
            $this->error('A demo organization already exists.');

            return self::FAILURE;
        }
        (new DatabaseSeeder)->run();     // reference data (modules, plans) is idempotent

        $password = Str::password(20, true, true, false, false);   // letters and digits only: easy to type on a phone
        $users = [];
        foreach (self::ROLES as $i => $role) {
            $users[$role] = User::query()->create(['name' => "Demo {$role}", 'email' => 'demo.'.Str::slug($role).'@salora-demo.example.test', 'password' => $password]);
        }
        $org = $provisioner->provision(['name' => 'DEMO Salora Teaching Hospital', 'owner_user_id' => $users['Organization Owner']->id, 'plan_code' => 'enterprise']);

        $org->demo_expires_at = now()->addHours((int) config('salora.demo.lifetime_hours', 72));
        $org->save();

        $tenant->runAs($org->id, function () use ($org, $users, $patients) {
            $facility = Facility::query()->create(['name' => 'DEMO Main Hospital', 'code' => 'DEMO1']);
            foreach (array_slice(self::ROLES, 1) as $role) {
                $m = OrganizationMembership::query()->create(['user_id' => $users[$role]->id, 'status' => 'active']);
                app(RoleTemplateSync::class)->assign($users[$role], $org->id, $role);
                DB::table('user_facilities')->insert(['id' => (string) Str::ulid(), 'organization_id' => $org->id, 'membership_id' => $m->id, 'facility_id' => $facility->id, 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            $ward = Ward::query()->create(['facility_id' => $facility->id, 'name' => 'DEMO General Ward', 'type' => 'general']);
            foreach (['A1', 'A2', 'A3', 'A4'] as $label) {
                Bed::query()->create(['facility_id' => $facility->id, 'ward_id' => $ward->id, 'label' => $label]);
            }
            foreach ([['DEMO-CONSULT', 'General consultation (demo price)', 'consultation', 500000], ['DEMO-BED', 'Ward bed per day (demo price)', 'bed', 1500000]] as [$code, $name, $cat, $price]) {
                BillableService::query()->create(['code' => $code, 'name' => $name, 'category' => $cat, 'price_minor' => $price]);
            }
            $this->seedPharmacy($facility, $users['Organization Owner']);
            $this->seedMarketplace($facility, $users['Organization Owner']);
            $this->seedOnlineBooking($facility, $users['Doctor']);
            foreach ([['Adaeze', 'Demopatient', 'female', '1988-03-14'], ['Tunde', 'Samplecase', 'male', '1975-11-02'], ['Hauwa', 'Fictional', 'female', '2015-07-21']] as [$first, $last, $sex, $dob]) {
                $patients->register(['first_name' => $first, 'last_name' => $last, 'date_of_birth' => $dob, 'sex' => $sex, 'registered_facility_id' => $facility->id], $users['Organization Owner'], true);
            }
        });

        $this->warn('DEMO DATA: invented people, medicines, stock and prices, for evaluation and training only. Never use it for real patients.');
        $this->info("Organization: {$org->name}");
        $this->line('Password for every demo account (shown once, not stored anywhere): '.$password);
        $this->table(['Role', 'Email'], array_map(fn ($r) => [$r, $users[$r]->email], self::ROLES));

        return self::SUCCESS;
    }

    /**
     * Two PUBLISHED marketplace listings (every name starts with DEMO), so the public website has something to show: the main hospital
     * (verified, with services, a doctor who has consented, and two medicines whose availability is copied from the stock ledger) and a
     * small unverified clinic in another state. Created through the same service the real flow uses, then approved as the owner.
     */
    private function seedMarketplace(Facility $facility, User $owner): void
    {
        $market = app(MarketplaceListingService::class);
        $main = $market->upsert($facility->id, [
            'display_name' => 'DEMO Main Hospital', 'facility_type' => 'hospital', 'state' => 'Lagos', 'lga' => 'Ikeja', 'city' => 'Ikeja', 'address_line' => '1 Demo Avenue (invented address)',
            'summary' => 'A demonstration hospital with outpatient, laboratory, imaging and maternity services.',
            'description' => "This listing is DEMO DATA created for evaluation. The hospital, its address, people and prices are invented.\n\nIt shows how a hospital appears to the public: services with starting prices, a doctor who has agreed to be listed, and the medicines its pharmacy advertises.",
            'phone' => '08030000001', 'email' => 'info@salora-demo.example.test', 'emergency_services' => true, 'insurers_accepted' => ['DEMO Health Insurance'], 'accepts_booking_requests' => true,
            'opening_hours' => ['mon' => '08:00-17:00', 'tue' => '08:00-17:00', 'wed' => '08:00-17:00', 'thu' => '08:00-17:00', 'fri' => '08:00-17:00', 'sat' => '09:00-13:00', 'sun' => 'Emergency only'],
        ]);
        foreach ([
            ['DEMO General consultation', 'consultation', 'See a doctor for a general check-up or a new problem.', 500000, 'Bring any previous test results and a list of your medicines.', null],
            ['DEMO Full blood count', 'laboratory', 'A common blood test.', 350000, 'No fasting needed.', 24],
            ['DEMO Chest X-ray', 'imaging', 'A standard chest X-ray.', 1200000, 'Remove jewellery from the chest area. Tell staff if you may be pregnant.', 6],
            ['DEMO Antenatal clinic visit', 'maternity', 'A routine antenatal check.', 800000, null, null],
        ] as [$name, $category, $description, $price, $prep, $hours]) {
            ServiceListing::query()->create(['profile_id' => $main->id, 'name' => $name, 'category' => $category, 'description' => $description, 'price_from_minor' => $price, 'prep_instructions' => $prep, 'turnaround_hours' => $hours, 'is_active' => true]);
        }
        MarketplaceProvider::query()->create(['profile_id' => $main->id, 'full_name' => 'Demo Doctor (invented)', 'title' => 'Dr', 'specialty' => 'General medicine', 'bio' => 'An invented doctor used to show how a profile looks.', 'languages' => ['English', 'Yoruba'], 'years_experience' => 12, 'licence_body' => 'MDCN', 'consent_recorded' => true, 'is_active' => true]);
        foreach (Medication::query()->where('is_controlled', false)->get() as $m) {
            MarketplaceMedicine::query()->create(['profile_id' => $main->id, 'medication_id' => $m->id, 'public_name' => trim($m->generic_name.' '.$m->strength), 'requires_prescription' => true]);
        }
        $market->submit($main->id);
        $market->review($main->id, 'approve', null, true, $owner);
        app(MedicineAvailabilityService::class)->refreshProfile($main->refresh());

        $clinicFacility = Facility::query()->create(['name' => 'DEMO Riverside Clinic', 'code' => 'DEMO2']);
        $clinic = $market->upsert($clinicFacility->id, [
            'display_name' => 'DEMO Riverside Clinic', 'facility_type' => 'clinic', 'state' => 'Rivers', 'city' => 'Port Harcourt', 'summary' => 'A small demonstration clinic (DEMO DATA).',
            'phone' => '08030000002', 'emergency_services' => false, 'accepts_booking_requests' => true,
        ]);
        ServiceListing::query()->create(['profile_id' => $clinic->id, 'name' => 'DEMO Clinic consultation', 'category' => 'consultation', 'description' => 'A general consultation.', 'price_from_minor' => 300000, 'is_active' => true]);
        $market->submit($clinic->id);
        $market->review($clinic->id, 'approve', null, false, $owner);
    }

    /** The demo doctor sees people every morning for the next four weeks, and patients may pick from those times. Nothing is payable online: no payment provider is connected. */
    private function seedOnlineBooking(Facility $facility, User $doctor): void
    {
        $membership = OrganizationMembership::query()->where('user_id', $doctor->id)->value('id');
        foreach (range(0, 6) as $weekday) {
            $schedule = DoctorSchedule::query()->create(['facility_id' => $facility->id, 'provider_membership_id' => $membership, 'weekday' => $weekday, 'start_time' => '09:00', 'end_time' => '13:00', 'slot_minutes' => 30, 'valid_from' => now()->format('Y-m-d')]);
            app(SlotGenerator::class)->generate($schedule->refresh(), CarbonImmutable::today(), CarbonImmutable::today()->addDays(27));
        }
        $listing = MarketplaceProfile::query()->where('facility_id', $facility->id)->firstOrFail();
        $listing->update(['online_booking' => true]);
        MarketplaceProvider::query()->where('profile_id', $listing->id)->update(['membership_id' => $membership]);
    }

    /** A dispensary with three labelled medicines and stock, one of them controlled, so dispensing (and its witness rule) can be tried. */
    private function seedPharmacy(Facility $facility, User $owner): void
    {
        $location = StockLocation::query()->create(['facility_id' => $facility->id, 'name' => 'DEMO Dispensary', 'type' => 'pharmacy']);
        foreach ([
            ['DEMO-PARA500', 'DEMO Paracetamol', 'tablet', '500 mg', false, 20000, 500],
            ['DEMO-AMOX500', 'DEMO Amoxicillin', 'capsule', '500 mg', false, 60000, 200],
            ['DEMO-MORPH10', 'DEMO Morphine', 'injection', '10 mg/mL', true, 250000, 50],
        ] as [$code, $name, $form, $strength, $controlled, $price, $qty]) {
            $item = InventoryItem::query()->create(['code' => $code, 'name' => trim($name.' '.$strength), 'type' => 'medication', 'unit' => $form, 'reorder_level' => 10, 'track_expiry' => true]);
            $medication = Medication::query()->create(['code' => $code, 'generic_name' => $name, 'form' => $form, 'strength' => $strength, 'is_controlled' => $controlled, 'requires_prescription' => true, 'sale_price_minor' => $price, 'inventory_item_id' => $item->id]);
            MedicationIngredient::query()->create(['medication_id' => $medication->id, 'name' => mb_strtolower($name), 'strength' => $strength]);
            $batch = InventoryBatch::query()->create(['item_id' => $item->id, 'batch_number' => 'DEMO-'.$code, 'expiry_date' => now()->addYear()->format('Y-m-d')]);
            app(InventoryService::class)->receive($item, $location, (string) $qty, $batch, 'opening', $owner);
        }
    }
}
