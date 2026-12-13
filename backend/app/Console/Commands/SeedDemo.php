<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Identity\Services\RoleTemplateSync;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Finance\Models\BillableService;
use App\Modules\Operations\Models\Bed;
use App\Modules\Operations\Models\Ward;
use App\Modules\Patients\Services\PatientService;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Services\OrganizationProvisioner;
use App\Support\Tenancy\TenantContext;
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

    protected $description = 'Create a labelled DEMO organization with sample staff, patients, beds and prices.';

    public const ROLES = ['Organization Owner', 'Hospital Administrator', 'Doctor', 'Nurse', 'Pharmacist', 'Cashier', 'Accountant', 'Human Resources Officer'];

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
            foreach ([['Adaeze', 'Demopatient', 'female', '1988-03-14'], ['Tunde', 'Samplecase', 'male', '1975-11-02'], ['Hauwa', 'Fictional', 'female', '2015-07-21']] as [$first, $last, $sex, $dob]) {
                $patients->register(['first_name' => $first, 'last_name' => $last, 'date_of_birth' => $dob, 'sex' => $sex, 'registered_facility_id' => $facility->id], $users['Organization Owner'], true);
            }
        });

        $this->warn('DEMO DATA: invented people and prices, for evaluation and training only. Never use it for real patients.');
        $this->info("Organization: {$org->name}");
        $this->line('Password for every demo account (shown once, not stored anywhere): '.$password);
        $this->table(['Role', 'Email'], array_map(fn ($r) => [$r, $users[$r]->email], self::ROLES));

        return self::SUCCESS;
    }
}
