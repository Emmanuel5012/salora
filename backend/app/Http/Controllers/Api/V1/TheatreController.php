<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Operations\Models\SurgicalCase;
use App\Modules\Operations\Models\Theatre;
use App\Modules\Operations\Services\TheatreService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TheatreController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly TheatreService $theatre) {}

    public function theatres(): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $q = Theatre::query()->orderBy('name');
        $this->limitFacilities($q);

        return response()->json(['data' => $q->get()]);
    }

    public function createTheatre(Request $request): JsonResponse
    {
        Gate::authorize('facilities.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())], 'name' => ['required', 'string', 'max:255'],
        ]);
        $this->facilityOr404($data['facility_id']);
        abort_if(Theatre::query()->where('facility_id', $data['facility_id'])->where('name', $data['name'])->exists(), 422, 'A theatre with that name already exists.');

        return response()->json(['data' => Theatre::query()->create($data)->refresh()], 201);
    }

    public function cases(Request $request): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $f = $request->validate(['facility_id' => ['nullable', 'string', 'size:26'], 'theatre_id' => ['nullable', 'string', 'size:26'], 'status' => ['nullable', Rule::in(['scheduled', 'in_progress', 'completed', 'cancelled'])], 'date' => ['nullable', 'date']]);
        $q = SurgicalCase::query()->orderBy('scheduled_start');
        $this->limitFacilities($q);
        foreach (['facility_id', 'theatre_id', 'status'] as $c) {
            isset($f[$c]) && $q->where($c, $f[$c]);
        }
        isset($f['date']) && $q->whereDate('scheduled_start', $f['date']);
        $rows = $q->limit(200)->get();
        $patients = $this->patientSummaries($rows->pluck('patient_id'));

        return response()->json(['data' => $rows->map(fn ($c) => $this->present($c) + ['patient' => $patients[$c->patient_id] ?? null])]);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $c = $this->caseOr404($id);

        return response()->json(['data' => $this->present($c) + ['checklists' => DB::table('case_checklists')->where('organization_id', $this->tenant->id())->where('case_id', $c->id)->orderBy('id')->get(['phase', 'confirmed_by', 'confirmed_at']),
            'patient' => $this->patientSummaries([$c->patient_id])[$c->patient_id] ?? null]]);
    }

    public function schedule(Request $request): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $org = $this->tenant->id();
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $org)],
            'patient_id' => ['required', Rule::exists('patients', 'id')->where('organization_id', $org)],
            'theatre_id' => ['required', Rule::exists('theatres', 'id')->where('organization_id', $org)],
            'procedure_name' => ['required', 'string', 'max:255'], 'laterality' => ['nullable', Rule::in(['left', 'right', 'bilateral', 'na'])],
            'scheduled_start' => ['required', 'date', 'after:2000-01-01', 'before:2037-12-31'], 'scheduled_end' => ['required', 'date', 'after:2000-01-01', 'before:2037-12-31'],
            'surgeon_membership_id' => ['required', 'string', 'size:26'], 'anaesthetist_membership_id' => ['nullable', 'string', 'size:26'], 'notes' => ['nullable', 'string', 'max:3000'],
        ]);
        $this->facilityOr404($data['facility_id']);

        return response()->json(['data' => $this->present($this->theatre->schedule($data, $request->user()))], 201);
    }

    public function consent(string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');

        return response()->json(['data' => $this->present($this->theatre->confirmConsent($this->caseOr404($id)->id, request()->user()))]);
    }

    public function checklist(Request $request, string $id, string $phase): JsonResponse
    {
        Gate::authorize('theatre.manage');
        abort_unless(isset(TheatreService::CHECKLIST[$phase]), 404);
        $data = $request->validate(['items' => ['required', 'array'], 'items.*' => ['boolean']]);

        return response()->json(['data' => $this->present($this->theatre->checklist($this->caseOr404($id)->id, $phase, $data['items'], $request->user()))], 201);
    }

    public function start(string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');

        return response()->json(['data' => $this->present($this->theatre->start($this->caseOr404($id)->id))]);
    }

    public function complete(string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');

        return response()->json(['data' => $this->present($this->theatre->complete($this->caseOr404($id)->id))]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        Gate::authorize('theatre.manage');
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);

        return response()->json(['data' => $this->present($this->theatre->cancel($this->caseOr404($id)->id, $data['reason']))]);
    }

    private function caseOr404(string $id): SurgicalCase
    {
        $c = SurgicalCase::query()->findOrFail($id);
        $this->facilityOr404($c->facility_id);

        return $c;
    }

    private function present(SurgicalCase $c): array
    {
        $out = $c->toArray();
        if (! $this->canReadClinical()) {
            $out['notes'] = null;
        }

        return $out;
    }
}
