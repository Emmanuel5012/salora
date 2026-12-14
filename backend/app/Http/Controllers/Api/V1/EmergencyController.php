<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Operations\Models\EdVisit;
use App\Modules\Operations\Services\EmergencyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class EmergencyController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly EmergencyService $ed) {}

    /** Open visits, most urgent first, then longest waiting. */
    public function board(Request $request): JsonResponse
    {
        Gate::authorize('emergency.manage');
        $q = EdVisit::query()->whereIn('status', EmergencyService::OPEN);
        $this->limitFacilities($q);
        $request->filled('facility_id') && $q->where('facility_id', $request->string('facility_id'));
        $rows = $q->get()->sortBy(fn ($v) => [$v->triage_category ? EmergencyService::PRIORITY[$v->triage_category] : 0, $v->arrived_at])->values();   // untriaged first: someone must look at them
        $patients = $this->patientSummaries($rows->pluck('patient_id'));

        return response()->json(['data' => $rows->map(fn ($v) => $this->present($v) + ['patient' => $patients[$v->patient_id] ?? null])]);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('emergency.manage');
        $v = $this->visit($id);
        $assessments = DB::table('ed_triage_assessments')->where('organization_id', $this->tenant->id())->where('visit_id', $v->id)->orderBy('id')->get()
            ->map(fn ($a) => ['category' => $a->category, 'findings' => $this->canReadClinical() ? Crypt::decryptString($a->findings) : null, 'assessed_at' => $a->assessed_at]);

        return response()->json(['data' => $this->present($v) + ['assessments' => $assessments, 'patient' => $this->patientSummaries([$v->patient_id])[$v->patient_id] ?? null]]);
    }

    public function register(Request $request): JsonResponse
    {
        Gate::authorize('emergency.manage');
        $org = $this->tenant->id();
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $org)],
            'patient_id' => ['nullable', Rule::exists('patients', 'id')->where('organization_id', $org)], 'temp_label' => ['nullable', 'string', 'max:100'],
            'arrival_mode' => ['required', Rule::in(['walk_in', 'ambulance', 'police', 'referral', 'other'])], 'complaint' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        $this->facilityOr404($data['facility_id']);

        return response()->json(['data' => $this->present($this->ed->register($data['facility_id'], $data['patient_id'] ?? null, $data['temp_label'] ?? null, $data['arrival_mode'], $data['complaint'], $request->user()))], 201);
    }

    public function triage(Request $request, string $id): JsonResponse
    {
        Gate::authorize('emergency.manage');
        $v = $this->visit($id);
        $data = $request->validate(['category' => ['required', Rule::in(array_keys(EmergencyService::PRIORITY))], 'findings' => ['required', 'string', 'min:3', 'max:3000']]);

        return response()->json(['data' => $this->present($this->ed->triage($v->id, $data['category'], $data['findings'], $request->user()))]);
    }

    public function startTreatment(Request $request, string $id): JsonResponse
    {
        Gate::authorize('emergency.manage');
        $v = $this->visit($id);
        $data = $request->validate(['clinician_membership_id' => ['nullable', 'string', 'size:26']]);

        return response()->json(['data' => $this->present($this->ed->startTreatment($v->id, $data['clinician_membership_id'] ?? $this->tenant->membership()->id, $request->user()))]);
    }

    public function identify(Request $request, string $id): JsonResponse
    {
        Gate::authorize('emergency.manage');
        $v = $this->visit($id);
        $data = $request->validate(['patient_id' => ['required', Rule::exists('patients', 'id')->where('organization_id', $this->tenant->id())]]);

        return response()->json(['data' => $this->present($this->ed->identify($v->id, $data['patient_id']))]);
    }

    public function close(Request $request, string $id): JsonResponse
    {
        Gate::authorize('emergency.manage');
        $v = $this->visit($id);
        $data = $request->validate([
            'outcome' => ['required', Rule::in(['admitted', 'discharged', 'transferred', 'lwbs', 'deceased'])], 'note' => ['nullable', 'string', 'max:500'],
            'bed_id' => ['required_if:outcome,admitted', 'nullable', Rule::exists('beds', 'id')->where('organization_id', $this->tenant->id())],
            'reason' => ['nullable', 'string', 'max:2000'], 'attending_membership_id' => ['nullable', 'string', 'size:26'],
            'died_at' => ['nullable', 'date'], 'cause_of_death' => ['nullable', 'string', 'max:2000'],
        ]);
        $dying = $data['outcome'] === 'deceased';
        if ($dying) {
            abort_unless($request->user()->can('clinical-notes.sign'), 403, 'Only a doctor can record a death.');
            abort_if(empty($data['died_at']), 422, 'Give the time of death.');
        }
        if ($data['outcome'] === 'admitted') {
            Gate::authorize('admissions.manage');
            abort_unless(request()->attributes->get('organization')?->hasModule('admissions'), 403, 'The admissions module is not enabled for this organization.');
        }

        $closed = \Illuminate\Support\Facades\DB::transaction(function () use ($v, $data, $dying, $request) {
            $closed = $this->ed->close($v->id, $data['outcome'], $data['note'] ?? null, $data, $request->user());
            if ($dying && $v->patient_id !== null) {
                app(\App\Modules\Clinical\Services\DeathService::class)->record(\App\Modules\Patients\Models\Patient::query()->findOrFail($v->patient_id), \Illuminate\Support\Carbon::parse($data['died_at']),
                    'ed', $v->facility_id, $data['cause_of_death'] ?? null, $request->user(), ['ed_visit_id' => $v->id]);
            } elseif ($dying) {
                // Nobody to update yet: keep the time and cause on the visit. Identifying the patient later records the death (see EmergencyService::identify).
                $closed->forceFill(['died_at' => \Illuminate\Support\Carbon::parse($data['died_at']), 'cause_of_death' => $data['cause_of_death'] ?? null, 'death_certified_by' => $request->user()->id])->save();
            }

            return $closed;
        });

        return response()->json(['data' => $this->present($closed)]);
    }

    private function visit(string $id): EdVisit
    {
        $v = EdVisit::query()->findOrFail($id);
        $this->facilityOr404($v->facility_id);

        return $v;
    }

    private function present(EdVisit $v): array
    {
        $out = $v->toArray();
        if (! $this->canReadClinical()) {
            $out['complaint'] = null;
        }

        return $out;
    }
}
