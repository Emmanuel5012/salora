<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Facilities\Models\Department;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class DepartmentController extends Controller
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('departments.view');
        $query = Department::query()->orderBy('name');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }
        if ($request->filled('facility_id')) {
            $query->where('facility_id', $request->string('facility_id'));
        }

        return response()->json($query->cursorPaginate(50));
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('departments.view');

        return response()->json(['data' => $this->find($id)]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('departments.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:30', 'alpha_dash'],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);
        $request->validate(['code' => [Rule::unique('departments', 'code')->where('facility_id', $data['facility_id'])]]);

        return response()->json(['data' => Department::query()->create($data)], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        Gate::authorize('departments.manage');
        $department = $this->find($id);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ]);
        $department->update($data);

        return response()->json(['data' => $department->refresh()]);
    }

    private function find(string $id): Department
    {
        $department = Department::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($department->facility_id), 404);

        return $department;
    }
}
