<?php

namespace Tests\Support;

use App\Models\User;
use App\Modules\Facilities\Models\Facility;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Identity\Services\RoleTemplateSync;
use App\Modules\Platform\Models\Organization;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\PatientService;
use App\Modules\Platform\Services\OrganizationProvisioner;
use App\Modules\Scheduling\Models\ScheduleSlot;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

trait MakesTenants
{
    public const PASSWORD = 'Str0ng-Passw0rd!x';

    protected function seedReferenceData(): void
    {
        $this->seed(DatabaseSeeder::class);
    }

    protected function makeOrg(string $name = 'Org A', string $plan = 'starter'): Organization
    {
        $owner = $this->makeUser(['name' => "$name Owner"]);

        return app(OrganizationProvisioner::class)->provision([
            'name' => $name, 'owner_user_id' => $owner->id, 'plan_code' => $plan,
        ]);
    }

    protected function makeUser(array $attributes = []): User
    {
        $user = new User(array_merge([
            'name' => 'User '.Str::random(5),
            'email' => Str::lower(Str::random(10)).'@example.test',
            'password' => self::PASSWORD,
        ], $attributes));
        $user->save();

        return $user;
    }

    /** A user who is an active member of $org with $role, optionally restricted to facilities. */
    protected function member(Organization $org, string $role, array $facilityIds = []): User
    {
        $user = $this->makeUser(['name' => "$role in {$org->name}"]);

        app(TenantContext::class)->runAs($org->id, function () use ($user, $org, $role, $facilityIds) {
            $membership = OrganizationMembership::query()->create(['user_id' => $user->id, 'status' => 'active']);
            app(RoleTemplateSync::class)->assign($user, $org->id, $role);
            foreach ($facilityIds as $facilityId) {
                DB::table('user_facilities')->insert([
                    'id' => (string) Str::ulid(), 'organization_id' => $org->id, 'membership_id' => $membership->id,
                    'facility_id' => $facilityId, 'is_primary' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        return $user;
    }

    protected function makeFacility(Organization $org, string $code, string $name = null): Facility
    {
        return app(TenantContext::class)->runAs($org->id, fn () => Facility::query()->create([
            'name' => $name ?? "Facility $code", 'code' => $code,
        ]));
    }

    protected function makePatient(Organization $org, Facility $facility, array $attributes = []): Patient
    {
        $actor = User::query()->first() ?? $this->makeUser();

        return app(TenantContext::class)->runAs($org->id, fn () => app(PatientService::class)->register(array_merge([
            'first_name' => 'Ada', 'last_name' => 'Okafor'.Str::random(4), 'date_of_birth' => '1990-05-17', 'sex' => 'female',
            'registered_facility_id' => $facility->id,
        ], $attributes), $actor, true));
    }

    /** A bookable slot with a given start (UTC) for a clinician membership. */
    protected function makeSlot(Organization $org, Facility $facility, string $providerMembershipId, \Carbon\CarbonInterface $startsAtUtc, int $minutes = 30): ScheduleSlot
    {
        return app(TenantContext::class)->runAs($org->id, fn () => ScheduleSlot::query()->create([
            'facility_id' => $facility->id, 'provider_membership_id' => $providerMembershipId,
            'starts_at' => $startsAtUtc->copy()->utc(), 'ends_at' => $startsAtUtc->copy()->utc()->addMinutes($minutes), 'status' => 'open',
        ]));
    }

    protected function membershipId(Organization $org, User $user): string
    {
        return app(TenantContext::class)->runAs($org->id, fn () => OrganizationMembership::query()->where('user_id', $user->id)->value('id'));
    }

    protected function platformUser(string $role): User
    {
        $user = $this->makeUser();
        $user->is_platform_staff = true;
        $user->platform_role = $role;
        $user->save();

        return $user;
    }

    /** Authenticate as $user and (optionally) select an organization. */
    protected function actingAsMember(User $user, ?Organization $org = null, array $abilities = ['full']): static
    {
        $this->app['auth']->forgetGuards();
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        Sanctum::actingAs($user, $abilities);

        return $org ? $this->withHeader('X-Organization', $org->id) : $this;
    }

    protected function inTenant(Organization $org, callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($org->id, $callback);
    }

    protected function can(User $user, Organization $org, string $permission): bool
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($org->id);
        $user->unsetRelation('roles')->unsetRelation('permissions');
        $result = $user->can($permission);
        $registrar->setPermissionsTeamId(null);

        return $result;
    }
}
