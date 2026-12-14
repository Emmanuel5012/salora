<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Facilities\Models\Facility;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class FacilityController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly \App\Modules\Platform\Services\Entitlements $limits) {}

    public function index(): JsonResponse
    {
        Gate::authorize('facilities.view');
        $query = Facility::query()->orderBy('name');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('id', $ids);
        }

        return response()->json($query->cursorPaginate(50));
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('facilities.view');

        return response()->json(['data' => $this->find($id)]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('facilities.manage');
        // Creating new facilities changes the organization's structure: requires org-wide access.
        Gate::authorize(config('salora.org_wide_role_permission'));

        $data = $this->validated($request, null);
        $this->limits->requireRoom($this->tenant->requireId(), 'max_facilities', $this->limits->facilityCount($this->tenant->requireId()), 'facilities');
        $facility = Facility::query()->create($data);

        return response()->json(['data' => $facility], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        Gate::authorize('facilities.manage');
        $facility = $this->find($id);
        $data = $this->validated($request, $facility);
        if (($data['status'] ?? null) === 'active' && $facility->status !== 'active') {   // bringing a closed facility back into service counts again
            $this->limits->requireRoom($this->tenant->requireId(), 'max_facilities', $this->limits->facilityCount($this->tenant->requireId()), 'facilities');
        }
        $facility->update($data);

        return response()->json(['data' => $facility->refresh()]);
    }

    private function find(string $id): Facility
    {
        $facility = Facility::query()->findOrFail($id);
        // Facility-level restriction: a facility outside the user's assignment does not exist for them.
        abort_unless($this->tenant->membership()->canAccessFacility($facility->id), 404);

        return $facility;
    }

    private function validated(Request $request, ?Facility $facility): array
    {
        $required = $facility ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:255'],
            'code' => [$required, 'string', 'max:30', 'alpha_dash',
                Rule::unique('facilities', 'code')->where('organization_id', $this->tenant->id())->ignore($facility?->id)],
            'type' => ['sometimes', Rule::in(['hospital', 'clinic', 'laboratory', 'pharmacy', 'diagnostic_centre'])],
            'parent_facility_id' => ['nullable', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'address_line' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'lga' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'country_code' => ['sometimes', 'string', 'size:2'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'timezone' => ['nullable', 'timezone'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ]);
    }
}
