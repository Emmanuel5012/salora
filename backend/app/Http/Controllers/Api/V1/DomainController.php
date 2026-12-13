<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Domains\DomainPresenter;
use App\Modules\Platform\Domains\DomainRegistry;
use App\Modules\Platform\Models\Organization;
use App\Modules\Platform\Models\TenantDomain;
use App\Support\Deployment\Roles;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** A hospital administrator's view of its own deployment and domains. Every domain is looked up inside the caller's own organization. */
class DomainController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly DomainRegistry $registry, private readonly DomainPresenter $presenter) {}

    public function deployment(Request $request): JsonResponse
    {
        Gate::authorize('deployment.view');
        /** @var Organization $org */
        $org = $request->attributes->get('organization');
        $instance = $org->deployment_instance_id ? DB::table('deployment_instances')->where('id', $org->deployment_instance_id)->first() : null;
        $environments = $instance ? DB::table('deployment_environments')->where('instance_id', $instance->id)->get(['kind', 'base_url', 'version', 'status']) : collect();

        return response()->json(['data' => [
            'model' => $instance->model ?? Roles::model(),
            'roles' => Roles::list(),
            'instance' => $instance ? ['name' => $instance->name, 'region' => $instance->region, 'software_version' => $instance->software_version, 'last_seen_at' => $instance->last_seen_at, 'status' => $instance->status] : null,
            'environments' => $environments,
            'domains' => TenantDomain::query()->where('organization_id', $org->id)->where('status', '<>', 'removed')->count(),
        ]]);
    }

    public function index(): JsonResponse
    {
        Gate::authorize('domains.view');
        $rows = TenantDomain::query()->where('organization_id', $this->tenant->requireId())->where('status', '<>', 'removed')->orderBy('hostname')->get();

        return response()->json(['data' => $rows->map(fn ($d) => $this->presenter->present($d))]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('domains.manage');
        $data = $request->validate([
            'hostname' => ['required', 'string', 'max:300'],
            'purpose' => ['required', Rule::in(TenantDomain::PURPOSES)],
            'facility_id' => ['nullable', 'string', 'size:26'],
            'certificate_mode' => ['nullable', Rule::in(['managed', 'manual'])],
        ]);
        $domain = $this->registry->register($request->attributes->get('organization'), $data['hostname'], $data['purpose'], $data['facility_id'] ?? null, $request->user(), $data['certificate_mode'] ?? null);

        return response()->json(['data' => $this->presenter->present($domain)], 201);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('domains.view');

        return response()->json(['data' => $this->presenter->present($this->mine($id))]);
    }

    /** Runs the next check now (the same checks a schedule runs) and says what is still missing. */
    public function verify(Request $request, string $id): JsonResponse
    {
        Gate::authorize('domains.manage');
        $domain = $this->mine($id);
        $result = $this->registry->verify($domain, $request->user());

        return response()->json(['data' => $this->presenter->present($domain->refresh()), 'checks' => $result['checks']]);
    }

    public function primary(Request $request, string $id): JsonResponse
    {
        Gate::authorize('domains.manage');

        return response()->json(['data' => $this->presenter->present($this->registry->makePrimary($this->mine($id), $request->user()))]);
    }

    public function suspend(Request $request, string $id): JsonResponse
    {
        Gate::authorize('domains.manage');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']])['reason'];

        return response()->json(['data' => $this->presenter->present($this->registry->suspend($this->mine($id), $reason, $request->user()))]);
    }

    public function reinstate(Request $request, string $id): JsonResponse
    {
        Gate::authorize('domains.manage');

        return response()->json(['data' => $this->presenter->present($this->registry->reinstate($this->mine($id), $request->user()))]);
    }

    public function retry(Request $request, string $id): JsonResponse
    {
        Gate::authorize('domains.manage');

        return response()->json(['data' => $this->presenter->present($this->registry->retry($this->mine($id), $request->user()))]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        Gate::authorize('domains.manage');
        $this->registry->remove($this->mine($id), $request->user());

        return response()->json(['data' => ['message' => 'The domain was removed. The hostname stays reserved for your organization for a while before anyone else can register it.']]);
    }

    /** Another organization's domain is a 404, not a 403: its existence is not shared. */
    private function mine(string $id): TenantDomain
    {
        return TenantDomain::query()->where('organization_id', $this->tenant->requireId())->where('status', '<>', 'removed')->findOrFail($id);
    }
}
