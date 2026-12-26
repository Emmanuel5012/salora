<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\AccessGrant;
use App\Modules\Platform\Demo\DemoHospital;
use App\Modules\Platform\Models\Module;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Models\Subscription;
use App\Modules\Platform\Models\SubscriptionPlan;
use App\Modules\Platform\Services\OrganizationProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PlatformOrganizationController extends Controller
{
    public function __construct(
        private readonly OrganizationProvisioner $provisioner,
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json(Organization::query()->orderBy('name')->cursorPaginate(50));
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => Organization::query()->with('subscriptions.plan')->findOrFail($id)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'type' => ['sometimes', Rule::in(['hospital_group', 'hospital', 'clinic', 'provider'])],
            'country_code' => ['sometimes', 'string', 'size:2'],
            'timezone' => ['sometimes', 'timezone'],
            'default_currency' => ['sometimes', 'string', 'size:3'],
            'plan_code' => ['sometimes', 'string', 'exists:subscription_plans,code'],
            'owner_email' => ['required', 'email', 'max:255'],
            'owner_name' => ['required', 'string', 'max:255'],
        ]);

        $organization = DB::transaction(function () use ($data) {
            $owner = User::query()->where('email', mb_strtolower($data['owner_email']))->first();
            if (! $owner) {
                $owner = new User(['name' => $data['owner_name'], 'email' => $data['owner_email'], 'password' => Str::random(40)]);
                $owner->status = 'invited';
                $owner->save();
            }

            return $this->provisioner->provision($data + ['owner_user_id' => $owner->id]);
        });

        $this->audit->record('platform.organization.provisioned', [
            'organization_id' => null, 'entity_type' => 'organization', 'entity_id' => $organization->id,
        ]);

        return response()->json(['data' => $organization], 201);
    }

    public function updateStatus(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['verified', 'suspended', 'closed'])]]);
        $organization = Organization::query()->findOrFail($id);
        if ($data['status'] === 'verified' && $organization->demoExpired()) {
            return response()->json(['error' => ['code' => 'demo_expired', 'message' => 'This demo has expired. Extend the demo to reactivate it.']], 422);
        }
        $organization->status = $data['status'];
        if ($data['status'] === 'verified') {
            $organization->verified_at = now();
        }
        $organization->save();

        return response()->json(['data' => $organization]);
    }

    /** Gives a demo organization a fresh period and reactivates it if it was suspended because it expired. */
    public function extendDemo(string $id): JsonResponse
    {
        $organization = Organization::query()->findOrFail($id);
        if (! $organization->isDemo()) {
            return response()->json(['error' => ['code' => 'not_a_demo', 'message' => 'Only a demo organization can be extended.']], 422);
        }
        $organization->demo_expires_at = now()->addHours((int) config('salora.demo.lifetime_hours', 72));
        if ($organization->status === 'suspended') {
            $organization->status = 'verified';
        }
        $organization->save();
        $this->audit->record('platform.organization.demo_extended', ['organization_id' => null, 'entity_type' => 'organization', 'entity_id' => $organization->id]);

        return response()->json(['data' => $organization]);
    }

    /**
     * Creates the demo hospital if there is none, adds what is missing and a new day of work, and gives it a fresh 72 hours. It only ever writes to the demo hospital.
     * On a server marked as production it refreshes a demo that is there but never creates one. The password is in the answer only when it was set by this call.
     */
    public function loadDemo(Request $request, DemoHospital $demo): JsonResponse
    {
        $newPassword = $request->validate(['new_password' => ['sometimes', 'boolean']])['new_password'] ?? false;
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < 180) {
            set_time_limit(180);        // only ever longer: where there is no limit (a command, a test run) none is set
        }

        return response()->json(['data' => $demo->load((bool) $newPassword, ! app()->environment('production'))]);
    }

    public function subscribe(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['plan_code' => ['required', 'exists:subscription_plans,code']]);
        $organization = Organization::query()->findOrFail($id);
        $plan = SubscriptionPlan::query()->where('code', $data['plan_code'])->firstOrFail();

        $subscription = $this->tenant->runAs($organization->id, function () use ($organization, $plan) {
            $subscription = new Subscription(['plan_id' => $plan->id, 'status' => 'active',
                'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
            $subscription->setAttribute('organization_id', $organization->id);
            $subscription->save();

            return $subscription;
        });
        $this->provisioner->enableModules($organization, $plan->included_modules ?? [], 'plan');

        return response()->json(['data' => $subscription->load('plan')], 201);
    }

    public function toggleModule(Request $request, string $id, string $code): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $organization = Organization::query()->findOrFail($id);
        $module = Module::query()->where('code', $code)->firstOrFail();
        abort_if($module->is_core, 422, 'Core modules cannot be changed.');

        if ($data['enabled']) {
            $this->provisioner->enableModules($organization, [$code], 'override');
        } else {
            DB::table('organization_modules')->where('organization_id', $organization->id)->where('module_id', $module->id)->delete();
        }
        $this->audit->record('platform.module.'.($data['enabled'] ? 'enabled' : 'disabled'), [
            'organization_id' => null, 'entity_type' => 'organization', 'entity_id' => $organization->id, 'changes' => ['module' => $code],
        ]);

        return response()->json(['data' => ['module' => $code, 'enabled' => $data['enabled']]]);
    }

    /** Sets or clears single package allowances for one organization (a contract term). Only known keys with the right type are accepted; each change is audited. */
    public function overrideEntitlements(Request $request, string $id, \App\Modules\Platform\Services\Entitlements $entitlements): JsonResponse
    {
        $d = $request->validate([
            'overrides' => ['present', 'array'],
            'overrides.max_domains' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'overrides.max_facilities' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'overrides.max_users' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'overrides.deployment_models' => ['array'],
            'overrides.deployment_models.*' => [Rule::in(['shared_saas', 'dedicated_cloud', 'on_premises'])],
            'overrides.webhooks' => ['boolean'],
            'overrides.advanced_auth' => ['boolean'],
            'overrides.branding' => [Rule::in(['basic', 'full'])],
            'reason' => ['required', 'string', 'min:5', 'max:300'],
        ]);
        $overrides = $d['overrides'] ?? [];
        $unknown = array_diff(array_keys((array) $request->input('overrides', [])), \App\Modules\Platform\Services\Entitlements::KEYS);
        if ($unknown) {
            return response()->json(['error' => ['code' => 'validation_failed', 'message' => 'Unknown allowance: '.implode(', ', $unknown)]], 422);
        }
        $org = Organization::query()->findOrFail($id);
        $sub = $this->tenant->runAs($org->id, fn () => Subscription::query()->where('organization_id', $org->id)->latest('created_at')->first());
        if (! $sub) {
            return response()->json(['error' => ['code' => 'no_subscription', 'message' => 'This organization has no subscription to override.']], 422);
        }
        $sub->forceFill(['entitlement_overrides' => $overrides ?: null])->save();
        $this->audit->record('platform.entitlements.overridden', ['organization_id' => $org->id, 'actor_user_id' => $request->user()->id, 'entity_type' => 'subscription', 'entity_id' => $sub->id, 'changes' => ['overrides' => $overrides, 'reason' => $d['reason']]]);

        return response()->json(['data' => $entitlements->summary($org)]);
    }

    /** Sets a package's price and billing cycle. Existing invoices keep the amount they were issued at; the new price applies from the next period. */
    public function updatePlan(Request $request, string $code): JsonResponse
    {
        $d = $request->validate(['price_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000'], 'billing_interval' => ['sometimes', Rule::in(['monthly', 'yearly'])], 'name' => ['sometimes', 'string', 'max:100'],
            'reason' => ['required', 'string', 'min:5', 'max:300']]);
        $plan = SubscriptionPlan::query()->where('code', $code)->firstOrFail();
        $before = $plan->only(['price_minor', 'billing_interval', 'name']);
        $plan->forceFill(collect($d)->except('reason')->all())->save();
        $this->audit->record('platform.plan.updated', ['actor_user_id' => $request->user()->id, 'entity_type' => 'subscription_plan', 'entity_id' => (string) $plan->id, 'justification' => $d['reason'],
            'changes' => ['before' => $before, 'after' => $plan->only(['price_minor', 'billing_interval', 'name'])]]);

        return response()->json(['data' => $plan->refresh()]);
    }

    public function invoices(Request $request, \App\Modules\Platform\Services\SubscriptionBilling $billing): JsonResponse
    {
        $q = DB::table('subscription_invoices')->orderByDesc('issued_at')->limit(200);
        if ($request->filled('organization_id')) {
            $q->where('organization_id', $request->string('organization_id')->toString());
        }
        if (in_array($request->input('status'), ['issued', 'paid', 'void'], true)) {
            $q->where('status', $request->input('status'));
        }
        $rows = $q->get()->map(fn ($i) => $billing->present($i));
        if ($request->boolean('overdue')) {
            $rows = $rows->where('overdue', true)->values();
        }

        return response()->json(['data' => $rows]);
    }

    public function invoicePaid(Request $request, string $id, \App\Modules\Platform\Services\SubscriptionBilling $billing): JsonResponse
    {
        $d = $request->validate(['reference' => ['required', 'string', 'min:3', 'max:100'], 'method' => ['required', Rule::in(['bank_transfer', 'card', 'cheque', 'cash', 'other'])]]);

        return response()->json(['data' => $billing->markPaid($id, $d['reference'], $d['method'], $request->user()->id)]);
    }

    public function invoiceVoid(Request $request, string $id, \App\Modules\Platform\Services\SubscriptionBilling $billing): JsonResponse
    {
        $d = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);

        return response()->json(['data' => $billing->void($id, $d['reason'], $request->user()->id)]);
    }

    public function plans(): JsonResponse
    {
        return response()->json(['data' => SubscriptionPlan::query()->orderBy('price_minor')->get()]);
    }

    /**
     * Support staff ask for time-limited access to an organization. Nothing is accessible until an
     * organization administrator approves the grant.
     */
    public function requestAccess(Request $request, string $id): JsonResponse
    {
        $min = config('salora.auth.justification_min_length');
        $data = $request->validate([
            'justification' => ['required', 'string', "min:{$min}", 'max:2000'],
            'hours' => ['required', 'integer', 'min:1', 'max:'.config('salora.auth.access_grant_max_hours')],
        ]);
        $organization = Organization::query()->findOrFail($id);

        $grant = $this->tenant->runAs($organization->id, function () use ($request, $data) {
            $grant = new AccessGrant([
                'grantee_user_id' => $request->user()->id, 'kind' => 'support', 'scope' => 'organization',
                'justification' => $data['justification'], 'starts_at' => now(), 'expires_at' => now()->addHours($data['hours']),
            ]);
            $grant->save();
            app(AuditLogger::class)->record('access.support.requested', [
                'entity_type' => 'access_grant', 'entity_id' => $grant->id, 'justification' => $data['justification'],
            ]);

            return $grant;
        });

        return response()->json(['data' => $grant], 201);
    }
}
