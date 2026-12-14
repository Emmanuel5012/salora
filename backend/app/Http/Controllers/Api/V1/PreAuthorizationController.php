<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\PreAuthorization;
use App\Modules\Finance\Services\PreAuthorizationService;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PreAuthorizationController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly PreAuthorizationService $preAuths) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $f = $request->validate(['status' => ['nullable', Rule::in(['requested', 'approved', 'declined', 'cancelled'])], 'patient_id' => ['nullable', 'string', 'size:26'], 'insurer_id' => ['nullable', 'string', 'size:26']]);
        $q = PreAuthorization::query()->latest('id');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $q->whereIn('facility_id', $ids);
        }
        foreach (['status', 'patient_id', 'insurer_id'] as $k) {
            isset($f[$k]) && $q->where($k, $f[$k]);
        }

        return response()->json(['data' => $q->limit(100)->get()->map(fn ($p) => $this->preAuths->present($p))]);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');

        return response()->json(['data' => $this->preAuths->present($this->find($id))]);
    }

    /** Record that authorization was asked of the insurer (outside this system) for a planned service. */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $org = $this->tenant->id();
        $data = $request->validate([
            'patient_id' => ['required', 'string', 'size:26'],
            'policy_id' => ['required', Rule::exists('patient_policies', 'id')->where('organization_id', $org)],
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $org)],
            'description' => ['required', 'string', 'min:5', 'max:2000'],
            'estimated_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);
        Patient::query()->where('status', 'active')->findOrFail($data['patient_id']);

        return response()->json(['data' => $this->preAuths->present($this->preAuths->request($data['patient_id'], $data['policy_id'], $data['facility_id'], $data['description'], $data['estimated_minor'], $request->user()))], 201);
    }

    /** Record the insurer's answer. */
    public function decide(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['approved', 'declined'])], 'authorization_code' => ['nullable', 'string', 'max:60'],
            'approved_minor' => ['nullable', 'integer', 'min:1', 'max:100000000000'], 'valid_until' => ['nullable', 'date'], 'note' => ['nullable', 'string', 'max:500'],
        ]);
        $pa = $this->find($id);

        return response()->json(['data' => $this->preAuths->present($this->preAuths->decide($pa, $data['outcome'], $data['authorization_code'] ?? null, $data['approved_minor'] ?? null,
            $data['valid_until'] ?? null, $data['note'] ?? null, $request->user()))]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        Gate::authorize('insurance.manage');

        return response()->json(['data' => $this->preAuths->present($this->preAuths->cancel($this->find($id), $request->user()))]);
    }

    private function find(string $id): PreAuthorization
    {
        $pa = PreAuthorization::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($pa->facility_id), 404);

        return $pa;
    }
}
