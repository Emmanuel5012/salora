<?php

namespace App\Modules\Platform\Services;

use App\Modules\Platform\Domains\DomainException;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What an organization's package allows, besides modules. Read from the plan, then the subscription's own overrides.
 * It fails closed: no usable subscription, or a key the plan does not know, means the most restrictive answer.
 * The package table lives in documentation/DEPLOYMENT_ARCHITECTURE.md section 10.
 */
class Entitlements
{
    public const KEYS = ['max_domains', 'deployment_models', 'webhooks', 'advanced_auth', 'branding', 'max_facilities', 'max_users'];

    /** Used when a plan has no value for a key, and for an organization without a subscription. */
    public const RESTRICTIVE = ['max_domains' => 1, 'deployment_models' => ['shared_saas'], 'webhooks' => false, 'advanced_auth' => false, 'branding' => 'basic', 'max_facilities' => 1, 'max_users' => 5];

    /** The shipped packages. The seeder writes these into the plans; an operator edits the plan rows, not this list. */
    public const PACKAGES = [
        'marketplace' => ['max_domains' => 1, 'deployment_models' => ['shared_saas'], 'webhooks' => false, 'advanced_auth' => false, 'branding' => 'basic', 'max_facilities' => 1, 'max_users' => 5],
        'starter' => ['max_domains' => 1, 'deployment_models' => ['shared_saas'], 'webhooks' => false, 'advanced_auth' => false, 'branding' => 'basic', 'max_facilities' => 1, 'max_users' => 25],
        'professional' => ['max_domains' => 5, 'deployment_models' => ['shared_saas', 'dedicated_cloud', 'on_premises'], 'webhooks' => true, 'advanced_auth' => false, 'branding' => 'full', 'max_facilities' => 5, 'max_users' => 200],
        'enterprise' => ['max_domains' => null, 'deployment_models' => ['shared_saas', 'dedicated_cloud', 'on_premises'], 'webhooks' => true, 'advanced_auth' => true, 'branding' => 'full', 'max_facilities' => null, 'max_users' => null],
    ];

    public function __construct(private readonly TenantContext $tenant) {}

    /** @return array{plan: ?string, status: ?string, values: array<string, mixed>, overridden: list<string>} */
    public function resolve(Organization|string $organization): array
    {
        $id = $organization instanceof Organization ? $organization->id : $organization;
        $sub = $this->tenant->runAs($id, fn () => Subscription::query()->where('organization_id', $id)->latest('created_at')->first());
        $usable = $sub && in_array($sub->status, ['active', 'trialing'], true);
        $plan = $usable ? SubscriptionPlan::query()->find($sub->plan_id) : null;

        $values = self::RESTRICTIVE;
        $overridden = [];
        if ($plan) {
            foreach (array_intersect_key($plan->entitlements ?? [], array_flip(self::KEYS)) as $k => $v) {
                $values[$k] = $v;
            }
            foreach (array_intersect_key($sub->entitlement_overrides ?? [], array_flip(self::KEYS)) as $k => $v) {
                $values[$k] = $v;
                $overridden[] = $k;
            }
        }

        sort($overridden);

        return ['plan' => $plan?->code, 'status' => $sub?->status, 'values' => $values, 'overridden' => $overridden];
    }

    public function value(Organization|string $organization, string $key): mixed
    {
        $values = $this->resolve($organization)['values'];

        // null is a real value (unlimited), so only an absent key falls back.
        return array_key_exists($key, $values) ? $values[$key] : (self::RESTRICTIVE[$key] ?? null);
    }

    public function allows(Organization|string $organization, string $key): bool
    {
        return $this->value($organization, $key) === true;
    }

    public function allowsModel(Organization|string $organization, string $model): bool
    {
        return in_array($model, (array) $this->value($organization, 'deployment_models'), true);
    }

    /** @throws DomainException with the code `not_in_package` */
    public function require(Organization|string $organization, string $key, string $what): void
    {
        if (! $this->allows($organization, $key)) {
            throw new DomainException('not_in_package', "{$what} is not part of this organization's package. Ask the platform operator about upgrading.", 403);
        }
    }

    /** @throws DomainException with the code `package_limit` */
    public function requireRoom(Organization|string $organization, string $key, int $current, string $what): void
    {
        $limit = $this->value($organization, $key);
        if ($limit !== null && $current >= (int) $limit) {
            throw new DomainException('package_limit', "This package allows {$limit} {$what}. Remove one or ask the platform operator about upgrading.", 403);
        }
    }

    /** Facilities that count against the package: the ones in service. */
    public function facilityCount(string $organizationId): int
    {
        return DB::table('facilities')->where('organization_id', $organizationId)->where('status', 'active')->count();
    }

    /** People who count against the package: active memberships (a person who was removed or suspended frees their place). */
    public function userCount(string $organizationId): int
    {
        return DB::table('organization_memberships')->where('organization_id', $organizationId)->where('status', 'active')->count();
    }

    /** What an administrator sees: the package, each allowance, and what is used now. */
    public function summary(Organization $org): array
    {
        $r = $this->resolve($org);

        return $r + ['usage' => ['domains' => DB::table('tenant_domains')->where('organization_id', $org->id)->where('status', '<>', 'removed')->count(),
            'facilities' => $this->facilityCount($org->id), 'users' => $this->userCount($org->id)]];
    }
}
