<?php

namespace App\Modules\Platform\Services;

use App\Models\User;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Identity\Services\RoleTemplateSync;
use App\Modules\Platform\Models\Module;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Creates an organization with its roles, core modules, trial subscription and (optionally) its owner. */
class OrganizationProvisioner
{
    public function __construct(private readonly TenantContext $tenant, private readonly RoleTemplateSync $roles) {}

    /**
     * @param  array{name:string,legal_name?:string,type?:string,country_code?:string,timezone?:string,default_currency?:string,owner_user_id?:int,plan_code?:string}  $data
     */
    public function provision(array $data): Organization
    {
        return DB::transaction(function () use ($data) {
            $organization = Organization::query()->create([
                'name' => $data['name'],
                'legal_name' => $data['legal_name'] ?? null,
                'slug' => $this->uniqueSlug($data['name']),
                'type' => $data['type'] ?? 'hospital',
                'country_code' => $data['country_code'] ?? 'NG',
                'timezone' => $data['timezone'] ?? 'Africa/Lagos',
                'default_currency' => $data['default_currency'] ?? 'NGN',
            ]);

            $this->roles->syncForOrganization($organization->id);
            $this->enableModules($organization, config('salora.core_modules'), 'core');
            $this->startTrial($organization, $data['plan_code'] ?? null);

            if (! empty($data['owner_user_id'])) {
                $this->tenant->runAs($organization->id, function () use ($data, $organization) {
                    $membership = OrganizationMembership::query()->create(['user_id' => $data['owner_user_id'], 'status' => 'active', 'is_default' => true]);
                    app(RoleTemplateSync::class)->assign(User::query()->findOrFail($data['owner_user_id']), $organization->id, 'Organization Owner');

                    return $membership;
                });
            }

            return $organization;
        });
    }

    public function enableModules(Organization $organization, array $codes, string $source): void
    {
        foreach (Module::query()->whereIn('code', $codes)->get() as $module) {
            DB::table('organization_modules')->updateOrInsert(
                ['organization_id' => $organization->id, 'module_id' => $module->id],
                ['id' => (string) Str::ulid(), 'source' => $source, 'enabled_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            );
        }
    }

    private function startTrial(Organization $organization, ?string $planCode): void
    {
        $plan = SubscriptionPlan::query()->where('code', $planCode ?? 'starter')->first();
        if (! $plan) {
            return;
        }
        $this->tenant->runAs($organization->id, function () use ($organization, $plan) {
            $subscription = new Subscription(['plan_id' => $plan->id, 'status' => 'trialing', 'trial_ends_at' => now()->addDays(14)]);
            $subscription->setAttribute('organization_id', $organization->id);
            $subscription->save();
        });
        $this->enableModules($organization, $plan->included_modules ?? [], 'plan');
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'organization';
        $slug = $base;
        $i = 1;
        while (Organization::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.(++$i);
        }

        return $slug;
    }
}
