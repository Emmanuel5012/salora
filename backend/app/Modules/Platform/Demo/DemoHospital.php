<?php

namespace App\Modules\Platform\Demo;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\MedicationAdministration;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Finance\Models\BillableService;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Identity\Services\RoleTemplateSync;
use App\Modules\Inventory\Models\InventoryBatch;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\PurchaseOrder;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\StockLocation;
use App\Modules\Inventory\Services\InventoryService;
use App\Modules\Laboratory\Models\LabRequest;
use App\Modules\Marketplace\Models\BookingRequest;
use App\Modules\Marketplace\Models\MarketplaceMedicine;
use App\Modules\Marketplace\Models\MarketplaceProfile;
use App\Modules\Marketplace\Models\MarketplaceProvider;
use App\Modules\Marketplace\Models\MarketplaceService as ServiceListing;
use App\Modules\Marketplace\Services\BookingRequestService;
use App\Modules\Marketplace\Services\MarketplaceService as MarketplaceListingService;
use App\Modules\Marketplace\Services\MedicineAvailabilityService;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\EdVisit;
use App\Modules\Operations\Models\LeaveRequest;
use App\Modules\Operations\Models\Shift;
use App\Modules\Operations\Models\Bed;
use App\Modules\Operations\Models\SurgicalCase;
use App\Modules\Operations\Models\Ward;
use App\Modules\Operations\Models\WardHandover;
use App\Modules\PatientPortal\Models\PatientAccount;
use App\Modules\PatientPortal\Models\PatientAccountLink;
use App\Modules\PatientPortal\Services\PatientLinkService;
use App\Modules\PatientPortal\Services\SlotBookingService;
use App\Modules\Patients\Models\Patient;
use App\Modules\Pharmacy\Models\Medication;
use App\Modules\Pharmacy\Models\MedicationIngredient;
use App\Modules\Platform\Domains\DomainRegistry;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Models\TenantDomain;
use App\Modules\Platform\Services\OrganizationProvisioner;
use App\Modules\Radiology\Models\ImagingRequest;
use App\Modules\Scheduling\Models\Appointment;
use App\Modules\Scheduling\Models\DoctorSchedule;
use App\Modules\Scheduling\Models\ScheduleSlot;
use App\Modules\Scheduling\Services\SlotGenerator;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * The one demonstration hospital: everything in it is invented, every account uses a reserved example address and every name on the public website starts with DEMO.
 *
 * load() creates it when there is none, adds whatever is missing, and gives it a new working day (see DemoActivity) and a fresh 72 hours. It recognises the
 * hospital by its own accounts AND the demo flag, so it can never write into a customer's records.
 */
class DemoHospital
{
    public const ROLES = ['Organization Owner', 'Hospital Administrator', 'Doctor', 'Nurse', 'Pharmacist', 'Cashier', 'Accountant', 'Human Resources Officer', 'Receptionist', 'Laboratory Scientist', 'Inventory Manager', 'Radiologist'];

    /** More people in a role, so that one can take over a shift or watch a controlled medicine being given, and an operation has its own team: name => role. */
    public const SECOND = ['Night Nurse' => 'Nurse', 'Surgeon' => 'Doctor', 'Nurse Anaesthetist' => 'Nurse'];

    public const PATIENT_EMAIL = 'demo.patient@salora-demo.example.test';

    /** Has an app account and a booking, but no patient record. */
    private const NEWCOMER_EMAIL = 'demo.newcomer@salora-demo.example.test';

    private const NAME = 'DEMO Salora Teaching Hospital';

    private const WEBSITE = 'appointments.demo-hospital.example.com';       // example.com is reserved for examples: nobody can own it

    /** What the person who pressed the button is told was added. */
    private const COUNTED = ['patients' => Patient::class, 'visits' => Encounter::class, 'laboratory requests' => LabRequest::class, 'imaging requests' => ImagingRequest::class, 'emergency visits' => EdVisit::class, 'hospital stays' => Admission::class, 'operations' => SurgicalCase::class, 'prescriptions' => Prescription::class, 'medicine records' => MedicationAdministration::class, 'handovers' => WardHandover::class, 'appointments' => Appointment::class, 'bills' => Invoice::class, 'requests for supplies' => PurchaseRequest::class, 'orders to suppliers' => PurchaseOrder::class, 'staff shifts' => Shift::class, 'leave requests' => LeaveRequest::class];

    /** @var array<int, array{part: string, reason: string}> */
    private array $problems = [];

    public function __construct(private readonly TenantContext $tenant, private readonly OrganizationProvisioner $provisioner, private readonly AuditLogger $audit) {}

    public static function email(string $role): string
    {
        return 'demo.'.Str::slug($role).'@salora-demo.example.test';
    }

    /** The demo hospital, or null. Both marks are needed: its own accounts and the flag that makes an organization a demo. */
    public function find(): ?Organization
    {
        $owner = User::query()->where('email', self::email('Organization Owner'))->value('id');

        return $owner ? Organization::query()->whereNotNull('demo_expires_at')
            ->whereIn('id', OrganizationMembership::withoutGlobalScopes()->where('user_id', $owner)->select('organization_id'))->orderBy('created_at')->first() : null;
    }

    /**
     * @return array{organization: Organization, created: bool, added: array<string, int>, not_loaded: array<int, array{part: string, reason: string}>, accounts: array<int, array{role: string, email: string}>, password: ?string}
     *         The password is there only when it was set just now. It is not kept anywhere.
     */
    public function load(bool $newPassword = false, bool $mayCreate = true): array
    {
        $store = Cache::getStore();
        $lock = $store instanceof LockProvider ? Cache::lock('salora-demo-load', 300) : null;
        if ($lock && ! $lock->get()) {
            throw new DemoException('already_loading', 'The demo data is being loaded right now. Wait a minute, then refresh the page.', 409);
        }
        try {
            return DB::transaction(fn () => $this->run($newPassword, $mayCreate));
        } finally {
            $lock?->release();
        }
    }

    private function run(bool $newPassword, bool $mayCreate): array
    {
        $this->problems = [];
        $organization = $this->find();
        $created = $organization === null;
        if ($created && ! $mayCreate) {
            throw new DemoException('demo_not_created', 'This server has no demo hospital yet, and one is never created here by a button because the server is marked as production. Run "php artisan salora:seed-demo --allow-production" on the server once. After that this button works.');
        }
        if ($created && User::withTrashed()->where('email', self::email('Organization Owner'))->exists()) {
            throw new DemoException('demo_not_recognised', 'The demo accounts exist, but their hospital is not marked as a demo. Nothing was changed.', 409);
        }
        if ($organization && ! in_array($organization->status, [...Organization::ACTIVE_STATUSES, 'suspended'], true)) {
            throw new DemoException('demo_closed', "The demo hospital is {$organization->status}. Reactivate it first.", 409);
        }

        // One password for every demo account, letters and digits only: easy to type on a phone. Without a new one, an account added now gets the password the others have.
        $password = $created || $newPassword ? Str::password(20, true, true, false, false) : null;
        $hash = $password ? Hash::make($password) : User::query()->where('email', self::email('Organization Owner'))->value('password');

        if ($created) {
            (new DatabaseSeeder)->run();     // reference data (modules, plans) is idempotent
        }
        $staff = $this->accounts($hash, $newPassword);
        $organization ??= $this->provisioner->provision(['name' => self::NAME, 'owner_user_id' => $staff['Organization Owner']->id, 'plan_code' => 'enterprise']);
        $organization->demo_expires_at = now()->addHours((int) config('salora.demo.lifetime_hours', 72));
        if ($organization->status === 'suspended') {
            $organization->status = 'verified';
        }
        $organization->save();

        $added = $this->tenant->runAs($organization->id, function () use ($organization, $staff, $hash, $newPassword) {
            $before = $this->count();
            $this->fill($organization, $staff, $hash, $newPassword);

            return array_filter(array_map(fn (int $now, int $was) => $now - $was, $this->count(), $before));
        });
        $added = array_combine(array_map(fn (int $i) => array_keys(self::COUNTED)[$i], array_keys($added)), $added);

        // Said on both trails: the platform's (who pressed the button) and the hospital's (that the entries around it were made by this, under the demo staff's names).
        $changes = ['created' => $created, 'new_password' => (bool) $password, 'added' => $added, 'not_loaded' => array_column($this->problems, 'part')];
        foreach ([null, $organization->id] as $trail) {
            $this->audit->record('platform.organization.demo_loaded', ['organization_id' => $trail, 'entity_type' => 'organization', 'entity_id' => $organization->id, 'changes' => $changes]);
        }

        return ['organization' => $organization, 'created' => $created, 'added' => $added, 'not_loaded' => $this->problems, 'password' => $password,
            'accounts' => [...array_map(fn (string $r) => ['role' => $r, 'email' => self::email($r)], [...self::ROLES, ...array_keys(self::SECOND)]), ['role' => 'Patient (website and patient app)', 'email' => self::PATIENT_EMAIL]]];
    }

    /** @return array<int, int> in the order of COUNTED */
    private function count(): array
    {
        return array_map(fn (string $model) => $model::query()->count(), array_values(self::COUNTED));
    }

    /**
     * One part of the demo. A visitor may have changed the demo hospital in a way that stops a part (a test switched off, an account suspended): that part is then left
     * exactly as it was and named in the answer, and the rest is still loaded. A database fault is different: it stops everything and nothing is kept.
     */
    public function part(string $name, callable $step): void
    {
        try {
            DB::transaction($step);
        } catch (QueryException $e) {
            throw $e;
        } catch (Throwable $e) {
            if (! property_exists($e, 'errorCode')) {
                report($e);
            }
            $this->problems[] = ['part' => $name, 'reason' => property_exists($e, 'errorCode') ? $e->getMessage() : 'It could not be loaded. The server log says why.'];
        }
    }

    /** @return array<string, User> */
    private function accounts(string $hash, bool $newPassword): array
    {
        $staff = [];
        foreach ([...self::ROLES, ...array_keys(self::SECOND)] as $role) {
            $staff[$role] = $user = User::query()->withTrashed()->firstOrCreate(['email' => self::email($role)], ['name' => "Demo {$role}", 'password' => $hash]);
            if ($user->trashed()) {
                $user->restore();
            }
            if ($newPassword && ! $user->wasRecentlyCreated) {
                $user->forceFill(['password' => $hash, 'failed_login_count' => 0, 'locked_until' => null])->save();
                $user->tokens()->delete();      // everyone who knew the old password is signed out
            }
        }

        return $staff;
    }

    /** @param array<string, User> $staff */
    private function fill(Organization $organization, array $staff, string $hash, bool $newPassword): void
    {
        $owner = $staff['Organization Owner'];
        $facility = Facility::query()->firstOrCreate(['code' => 'DEMO1'], ['name' => 'DEMO Main Hospital']);
        foreach (array_slice(self::ROLES, 1) as $role) {
            $this->employ($organization, $facility, $staff[$role], $role);
        }
        foreach (self::SECOND as $who => $role) {
            $this->employ($organization, $facility, $staff[$who], $role);
        }
        $doctor = OrganizationMembership::query()->where('user_id', $staff['Doctor']->id)->value('id');

        $this->part('Wards and prices', fn () => $this->wardsAndPrices($facility));
        $this->part('Pharmacy', fn () => $this->pharmacy($facility, $owner));
        app(DemoStock::class)->load($facility, $staff, $this->part(...));
        $this->part('Public website', fn () => $this->marketplace($facility, $owner));
        $this->part('Online booking times', fn () => $this->onlineBooking($facility, $doctor));
        $this->part('Website address', fn () => $this->website($organization));

        $day = app(DemoActivity::class);
        $today = $day->at($facility, $staff, $doctor);
        $theatre = app(DemoTheatre::class);
        $theatre->at($facility, $staff);
        app(DemoHistory::class)->load($facility, $staff, $doctor, $day, $theatre, $today, $this->part(...));        // first, so that numbers on bills and records run on from the oldest
        $day->load($this->part(...));
        app(DemoEmergency::class)->load($facility, $staff, $doctor, $day->patient(...), $day->startOfToday(), $this->part(...));
        app(DemoImaging::class)->load($facility, $staff, $day->patient(...), $day->startOfToday(), $this->part(...));
        $theatre->load($today, $this->part(...));
        app(DemoStaff::class)->load($facility, $staff, $day->startOfToday(), $this->part(...));
        $this->part('Patient app account', fn () => $this->patientApp($facility, $day->patient('Demopatient'), $staff['Receptionist'], $hash, $newPassword));
        $this->part('Booking requests', fn () => $this->bookingRequests($facility));
    }

    private function employ(Organization $organization, Facility $facility, User $user, string $role): void
    {
        if (OrganizationMembership::query()->where('user_id', $user->id)->exists()) {
            return;
        }
        $m = OrganizationMembership::query()->create(['user_id' => $user->id, 'status' => 'active']);
        app(RoleTemplateSync::class)->assign($user, $organization->id, $role);
        DB::table('user_facilities')->insert(['id' => (string) Str::ulid(), 'organization_id' => $organization->id, 'membership_id' => $m->id, 'facility_id' => $facility->id, 'is_primary' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function wardsAndPrices(Facility $facility): void
    {
        foreach ([['DEMO General Ward', 'general', 1500000, 'A', 6], ['DEMO Children\'s Ward', 'paediatric', 1200000, 'C', 4], ['DEMO Maternity Ward', 'maternity', 2000000, 'M', 4]] as [$name, $type, $price, $letter, $beds]) {
            $ward = Ward::query()->firstOrCreate(['facility_id' => $facility->id, 'name' => $name], ['type' => $type, 'daily_rate_minor' => $price]);
            $ward->daily_rate_minor === null && $ward->update(['daily_rate_minor' => $price]);      // a demo from before wards had a price
            for ($n = 1; $n <= $beds; $n++) {
                Bed::query()->firstOrCreate(['ward_id' => $ward->id, 'label' => $letter.$n], ['facility_id' => $facility->id]);
            }
        }
        foreach ([['DEMO-CONSULT', 'General consultation (demo price)', 'consultation', 500000], ['DEMO-BED', 'Ward bed per day (demo price)', 'bed', 1500000]] as [$code, $name, $cat, $price]) {
            BillableService::query()->firstOrCreate(['code' => $code], ['name' => $name, 'category' => $cat, 'price_minor' => $price]);
        }
    }

    /** A dispensary with labelled medicines and stock, one of them controlled, so dispensing (and its witness rule) can be tried. Topped up when nearly used up. */
    private function pharmacy(Facility $facility, User $owner): void
    {
        $stock = app(InventoryService::class);
        $location = StockLocation::query()->firstOrCreate(['facility_id' => $facility->id, 'name' => 'DEMO Dispensary'], ['type' => 'pharmacy']);
        foreach ([
            ['DEMO-PARA500', 'DEMO Paracetamol', 'tablet', '500 mg', false, 20000, 500],
            ['DEMO-AMOX500', 'DEMO Amoxicillin', 'capsule', '500 mg', false, 60000, 200],
            ['DEMO-MORPH10', 'DEMO Morphine', 'injection', '10 mg/mL', true, 250000, 50],
            ['DEMO-AMLO5', 'DEMO Amlodipine', 'tablet', '5 mg', false, 15000, 300],
            ['DEMO-INSUL100', 'DEMO Insulin', 'injection', '100 units/mL', false, 450000, 40],          // these three are for the wards
            ['DEMO-ARTES60', 'DEMO Artesunate', 'injection', '60 mg', false, 300000, 60],
            ['DEMO-SALBU100', 'DEMO Salbutamol', 'inhaler', '100 mcg', false, 350000, 30],
        ] as [$code, $name, $form, $strength, $controlled, $price, $qty]) {
            $item = InventoryItem::query()->firstOrCreate(['code' => $code], ['name' => trim($name.' '.$strength), 'type' => 'medication', 'unit' => $form, 'reorder_level' => 10, 'track_expiry' => true]);
            $medication = Medication::query()->firstOrCreate(['code' => $code], ['generic_name' => $name, 'form' => $form, 'strength' => $strength, 'is_controlled' => $controlled, 'requires_prescription' => true, 'sale_price_minor' => $price, 'inventory_item_id' => $item->id]);
            if ($medication->wasRecentlyCreated) {
                MedicationIngredient::query()->create(['medication_id' => $medication->id, 'name' => mb_strtolower($name), 'strength' => $strength]);
            }
            if ((float) $stock->onHand($item->id, $facility->id) < $qty / 5) {
                $expiry = now()->addYear();
                $batch = InventoryBatch::query()->where('item_id', $item->id)->where('expiry_date', '>', now()->addMonth())->first()
                    ?? InventoryBatch::query()->create(['item_id' => $item->id, 'batch_number' => $medication->wasRecentlyCreated ? 'DEMO-'.$code : 'DEMO-'.$code.'-'.$expiry->format('ymd'), 'expiry_date' => $expiry->format('Y-m-d')]);
                $stock->receive($item, $location, (string) $qty, $batch, 'opening', $owner);
            }
        }
    }

    /**
     * Two PUBLISHED marketplace listings (every name starts with DEMO), so the public website has something to show: the main hospital
     * (verified, with services, a doctor who has consented, and two medicines whose availability is copied from the stock ledger) and a
     * small unverified clinic in another state. Created through the same service the real flow uses, then approved as the owner.
     */
    private function marketplace(Facility $facility, User $owner): void
    {
        $market = app(MarketplaceListingService::class);
        if (! MarketplaceProfile::query()->where('facility_id', $facility->id)->exists()) {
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
            foreach (Medication::query()->whereIn('code', ['DEMO-PARA500', 'DEMO-AMOX500'])->get() as $m) {
                MarketplaceMedicine::query()->create(['profile_id' => $main->id, 'medication_id' => $m->id, 'public_name' => trim($m->generic_name.' '.$m->strength), 'requires_prescription' => true]);
            }
            $market->submit($main->id);
            $market->review($main->id, 'approve', null, true, $owner);
            app(MedicineAvailabilityService::class)->refreshProfile($main->refresh());
        }

        $second = Facility::query()->firstOrCreate(['code' => 'DEMO2'], ['name' => 'DEMO Riverside Clinic']);
        if (! MarketplaceProfile::query()->where('facility_id', $second->id)->exists()) {
            $clinic = $market->upsert($second->id, [
                'display_name' => 'DEMO Riverside Clinic', 'facility_type' => 'clinic', 'state' => 'Rivers', 'city' => 'Port Harcourt', 'summary' => 'A small demonstration clinic (DEMO DATA).',
                'phone' => '08030000002', 'emergency_services' => false, 'accepts_booking_requests' => true,
            ]);
            ServiceListing::query()->create(['profile_id' => $clinic->id, 'name' => 'DEMO Clinic consultation', 'category' => 'consultation', 'description' => 'A general consultation.', 'price_from_minor' => 300000, 'is_active' => true]);
            $market->submit($clinic->id);
            $market->review($clinic->id, 'approve', null, false, $owner);
        }
    }

    /** The demo doctor sees people every morning for the next four weeks, and patients may pick from those times. Nothing is payable online: no payment provider is connected. */
    private function onlineBooking(Facility $facility, string $doctor): void
    {
        $listing = MarketplaceProfile::query()->where('facility_id', $facility->id)->firstOrFail();
        if (! DoctorSchedule::query()->where('provider_membership_id', $doctor)->exists()) {
            foreach (range(0, 6) as $weekday) {
                DoctorSchedule::query()->create(['facility_id' => $facility->id, 'provider_membership_id' => $doctor, 'weekday' => $weekday, 'start_time' => '09:00', 'end_time' => '13:00', 'slot_minutes' => 30, 'valid_from' => now()->format('Y-m-d')]);
            }
            $listing->update(['online_booking' => true]);
            MarketplaceProvider::query()->where('profile_id', $listing->id)->whereNull('membership_id')->update(['membership_id' => $doctor]);
        }
        foreach (DoctorSchedule::query()->where('provider_membership_id', $doctor)->where('is_active', true)->get() as $schedule) {
            app(SlotGenerator::class)->generate($schedule, CarbonImmutable::today(), CarbonImmutable::today()->addDays(27));   // times already there are left alone
        }
    }

    /** A web address waiting to be proved. It never becomes active, because nobody controls that name: showing it as working would be untrue. */
    private function website(Organization $organization): void
    {
        $registry = app(DomainRegistry::class);
        $existing = TenantDomain::query()->where('organization_id', $organization->id)->where('hostname', self::WEBSITE)->first();
        if ($existing?->status === 'failed') {
            $registry->remove($existing);       // it ran out of time, as an unproved address does: start it again
        }
        if (! $existing || in_array($existing->refresh()->status, ['removed'], true)) {
            $registry->register($organization, self::WEBSITE, 'appointments', null);
        }
    }

    /** A person who can sign in on the website and in the patient app, with the first patient's record opened to them by the front desk. */
    private function patientApp(Facility $facility, ?Patient $patient, User $receptionist, string $hash, bool $newPassword): void
    {
        $account = PatientAccount::query()->where('email', self::PATIENT_EMAIL)->first();
        if (! $account) {
            $account = new PatientAccount(['first_name' => 'Adaeze', 'last_name' => 'Demopatient', 'email' => self::PATIENT_EMAIL, 'phone' => '08030000003', 'date_of_birth' => '1988-03-14', 'sex' => 'female', 'password' => $hash]);
            $account->forceFill(['consent_at' => now(), 'notice_version' => config('salora.marketplace.notice_version')])->save();
            $account->refresh();
        } elseif ($newPassword) {
            $account->forceFill(['password' => $hash, 'failed_login_count' => 0, 'locked_until' => null])->save();
            $account->tokens()->delete();
        }
        if ($patient && ! PatientAccountLink::query()->where('patient_account_id', $account->id)->exists()) {
            $links = app(PatientLinkService::class);
            $links->connect($patient, $links->issueCode($account)['code'], false, $receptionist);
        }
        // Two times picked in the app, waiting for the hospital to say yes: by the patient the hospital knows, and by somebody it has never seen, who has to be registered.
        $this->bookOnline($facility, $account, 3, 'Blood pressure check (demo)');
        $new = PatientAccount::query()->where('email', self::NEWCOMER_EMAIL)->first();
        if (! $new) {
            // Nobody signs in as this person, so the password is thrown away.
            $new = new PatientAccount(['first_name' => 'Kelechi', 'last_name' => 'Demonewcomer', 'email' => self::NEWCOMER_EMAIL, 'phone' => '08030000005', 'date_of_birth' => '1995-09-21', 'sex' => 'male', 'password' => Hash::make(Str::random(40))]);
            $new->forceFill(['consent_at' => now(), 'notice_version' => config('salora.marketplace.notice_version')])->save();
            $new->refresh();
        }
        $this->bookOnline($facility, $new, 1, 'First visit, often tired (demo)');
    }

    /** Books the first free time from so many days ahead, unless this person has a booking that is still to come. */
    private function bookOnline(Facility $facility, PatientAccount $account, int $days, string $note): void
    {
        $profile = MarketplaceProfile::query()->where('facility_id', $facility->id)->first();
        if (! $profile?->online_booking || BookingRequest::query()->where('patient_account_id', $account->id)->whereIn('status', SlotBookingService::OPEN)->where('slot_ends_at', '>', now()->utc())->exists()) {
            return;
        }
        $slot = ScheduleSlot::query()->where('facility_id', $facility->id)->where('status', 'open')->where('starts_at', '>', now()->addDays($days))->orderBy('starts_at')->value('id');
        $service = ServiceListing::query()->where('profile_id', $profile->id)->where('is_active', true)->where('category', 'consultation')->value('id');
        if ($slot && $service) {
            app(SlotBookingService::class)->book($account, $profile, $slot, $service, $note);
        }
    }

    /** A request from somebody without an account, sent from the public website. */
    private function bookingRequests(Facility $facility): void
    {
        $profile = MarketplaceProfile::query()->where('facility_id', $facility->id)->where('status', 'published')->first();
        if ($profile?->accepts_booking_requests && ! BookingRequest::query()->where('profile_id', $profile->id)->whereNull('patient_account_id')->where('status', 'new')->exists()) {
            app(BookingRequestService::class)->create($profile, ['name' => 'Demo Visitor', 'phone' => '08030000004', 'note' => 'Routine check-up (demo)', 'preferred_date' => now()->addDays(2)->format('Y-m-d'), 'preferred_window' => 'morning',
                'service_id' => ServiceListing::query()->where('profile_id', $profile->id)->where('is_active', true)->where('category', 'consultation')->value('id')]);
        }
    }
}
