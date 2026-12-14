<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Platform\Domains\DomainException;
use App\Modules\Platform\Domains\Hostname;
use App\Modules\Platform\Models\DeploymentEnvironment;
use App\Modules\Platform\Models\DeploymentInstance;
use App\Modules\Platform\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Registered deployments and which organizations run on them. No secrets and no connection strings are accepted or shown. */
class PlatformDeploymentController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        $instances = DeploymentInstance::query()->with('environments')->orderBy('name')->get();
        $orgCounts = DB::table('organizations')->whereNotNull('deployment_instance_id')->selectRaw('deployment_instance_id, count(*) n')->groupBy('deployment_instance_id')->pluck('n', 'deployment_instance_id');
        $domainCounts = DB::table('tenant_domains')->join('organizations', 'organizations.id', '=', 'tenant_domains.organization_id')->whereNotNull('organizations.deployment_instance_id')->where('tenant_domains.status', 'active')
            ->selectRaw('organizations.deployment_instance_id i, count(*) n')->groupBy('organizations.deployment_instance_id')->pluck('n', 'i');

        return response()->json(['data' => $instances->map(fn ($i) => [
            'id' => $i->id, 'name' => $i->name, 'model' => $i->model, 'region' => $i->region, 'status' => $i->status, 'software_version' => $i->software_version, 'last_seen_at' => $i->last_seen_at?->toIso8601String(),
            'hosting_contact' => $i->hosting_contact, 'organizations' => (int) ($orgCounts[$i->id] ?? 0), 'active_domains' => (int) ($domainCounts[$i->id] ?? 0),
            'environments' => $i->environments->map(fn ($e) => $e->only(['id', 'kind', 'base_url', 'api_base_url', 'edge_hostname', 'edge_addresses', 'version', 'status'])),
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('deployment_instances', 'name')], 'model' => ['required', Rule::in(DeploymentInstance::MODELS)],
            'region' => ['nullable', 'string', 'max:40'], 'hosting_contact' => ['nullable', 'string', 'max:255'],
            'environment' => ['nullable', 'array'], 'environment.kind' => ['required_with:environment', Rule::in(DeploymentEnvironment::KINDS)],
            'environment.base_url' => ['nullable', 'string', 'max:255', 'url:https'], 'environment.api_base_url' => ['nullable', 'string', 'max:255', 'url:https'],
            'environment.edge_hostname' => ['nullable', 'string', 'max:253'], 'environment.edge_addresses' => ['nullable', 'array', 'max:8'], 'environment.edge_addresses.*' => ['ip'],
            'environment.database_ref' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9_.:-]+$/'],
        ]);
        $instance = DB::transaction(function () use ($d, $request) {
            $instance = new DeploymentInstance(collect($d)->only(['name', 'model', 'region', 'hosting_contact'])->all());
            $instance->save();
            if (! empty($d['environment'])) {
                $env = $d['environment'];
                if (! empty($env['edge_hostname'])) {
                    $env['edge_hostname'] = Hostname::normalize($env['edge_hostname']);
                }
                (new DeploymentEnvironment($env + ['instance_id' => $instance->id]))->save();
            }
            $this->audit->record('deployment.instance_registered', ['organization_id' => null, 'actor_user_id' => $request->user()->id, 'entity_type' => 'deployment_instance', 'entity_id' => $instance->id, 'changes' => ['name' => $instance->name, 'model' => $instance->model]]);

            return $instance;
        });

        return response()->json(['data' => $instance->load('environments')], 201);
    }

    /** Places an organization on an instance. A dedicated or hospital-owned instance serves exactly one organization. */
    public function assign(Request $request, string $organizationId): JsonResponse
    {
        $instanceId = $request->validate(['instance_id' => ['nullable', 'string', 'size:26']])['instance_id'] ?? null;
        $org = Organization::query()->findOrFail($organizationId);
        if ($instanceId !== null) {
            $instance = DeploymentInstance::query()->findOrFail($instanceId);
            if (! app(\App\Modules\Platform\Services\Entitlements::class)->allowsModel($org, $instance->model)) {
                throw new DomainException('not_in_package', 'This organization\'s package does not include that deployment model.', 422);
            }
            $others = Organization::query()->where('deployment_instance_id', $instance->id)->where('id', '<>', $org->id)->count();
            if ($instance->model !== 'shared_saas' && $others > 0) {
                throw new DomainException('instance_single_tenant', 'A dedicated or hospital-owned deployment serves one organization only.', 422);
            }
        }
        $org->forceFill(['deployment_instance_id' => $instanceId])->save();
        $this->audit->record('deployment.organization_assigned', ['organization_id' => $org->id, 'actor_user_id' => $request->user()->id, 'entity_type' => 'organization', 'entity_id' => $org->id, 'changes' => ['instance_id' => $instanceId]]);

        return response()->json(['data' => ['organization_id' => $org->id, 'instance_id' => $instanceId]]);
    }
}
