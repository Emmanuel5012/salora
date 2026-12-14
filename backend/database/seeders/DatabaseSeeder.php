<?php

namespace Database\Seeders;

use App\Modules\Identity\Services\RoleTemplateSync;
use App\Modules\Platform\Models\Module;
use App\Modules\Platform\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

/**
 * Reference data only (modules, plans, permission catalogue). No users and no demo tenants:
 * platform admins are created explicitly with `php artisan salora:create-platform-admin`.
 */
class DatabaseSeeder extends Seeder
{
    public const MODULES = [
        'identity' => ['Identity & Access', true], 'facilities' => ['Facilities', true], 'audit' => ['Audit', true],
        'patients' => ['Patients', false], 'scheduling' => ['Appointments & Queues', false], 'clinical' => ['Clinical / EMR', false],
        'nursing' => ['Nursing', false], 'laboratory' => ['Laboratory', false], 'radiology' => ['Radiology', false],
        'pharmacy' => ['Pharmacy', false], 'inventory' => ['Inventory & Procurement', false], 'finance' => ['Billing & Finance', false],
        'insurance' => ['Insurance & HMO', false], 'admissions' => ['Admissions & Wards', false], 'emergency' => ['Emergency & Triage', false],
        'theatre' => ['Operating Theatre', false], 'hr' => ['Human Resources', false], 'communication' => ['Communication', false],
        'reporting' => ['Reporting & Analytics', false], 'marketplace' => ['Marketplace Listing', false], 'sync' => ['Offline Sync', false],
    ];

    public function run(): void
    {
        foreach (self::MODULES as $code => [$name, $core]) {
            Module::query()->updateOrCreate(['code' => $code], ['name' => $name, 'is_core' => $core]);
        }

        $starter = ['patients', 'scheduling', 'clinical', 'laboratory', 'pharmacy', 'inventory', 'finance'];
        $plans = [
            ['code' => 'marketplace', 'name' => 'Marketplace listing', 'price_minor' => 0, 'limits' => ['facilities' => 1, 'users' => 5], 'included_modules' => ['marketplace']],
            ['code' => 'starter', 'name' => 'Standard', 'price_minor' => 0, 'limits' => ['facilities' => 1, 'users' => 25], 'included_modules' => $starter],
            ['code' => 'professional', 'name' => 'Professional', 'price_minor' => 0, 'limits' => ['facilities' => 5, 'users' => 200],
                'included_modules' => array_merge($starter, ['nursing', 'radiology', 'inventory', 'insurance', 'admissions', 'emergency', 'theatre', 'hr', 'marketplace', 'sync', 'communication', 'reporting'])],
            ['code' => 'enterprise', 'name' => 'Enterprise', 'price_minor' => 0, 'limits' => ['facilities' => null, 'users' => null],
                'included_modules' => array_keys(self::MODULES)],
        ];
        // Prices are intentionally 0 placeholders: pricing is a commercial decision, not a code default.
        foreach ($plans as $plan) {
            SubscriptionPlan::query()->updateOrCreate(['code' => $plan['code']], $plan + ['billing_interval' => 'monthly', 'currency' => 'NGN', 'entitlements' => \App\Modules\Platform\Services\Entitlements::PACKAGES[$plan['code']]]);
        }

        app(RoleTemplateSync::class)->syncPermissions();

        $this->call(DiagnosisSeeder::class);
    }
}
