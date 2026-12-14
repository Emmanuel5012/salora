<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\DeathRecord;
use App\Modules\Clinical\Services\DeathService;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class DeathController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly DeathService $deaths, private readonly AuditLogger $audit) {}

    /** Record a death outside an admission, emergency visit or encounter (a patient brought in dead, a death reported afterwards). Doctors only. */
    public function store(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('clinical-notes.sign');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'died_at' => ['required', 'date'], 'place' => ['required', Rule::in(DeathService::PLACES)], 'cause_of_death' => ['nullable', 'string', 'max:2000'],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);
        $patient = Patient::query()->findOrFail($patientId);
        $record = $this->deaths->record($patient, Carbon::parse($data['died_at']), $data['place'], $data['facility_id'], $data['cause_of_death'] ?? null, $request->user());

        return response()->json(['data' => $this->present($record, $request)], 201);
    }

    public function show(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('patients.view');
        $patient = Patient::query()->findOrFail($patientId);
        $record = DeathRecord::query()->where('patient_id', $patient->id)->orderByDesc('created_at')->orderByDesc('id')->first();
        abort_if($record === null, 404);
        $this->audit->record('patient.death_record_viewed', ['entity_type' => 'patient', 'entity_id' => $patient->id, 'facility_id' => $record->facility_id]);

        return response()->json(['data' => $this->present($record, $request)]);
    }

    /** A death recorded in error. Needs its own permission and a reason; the patient is active again, but what recording it cancelled stays cancelled. */
    public function reverse(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('patients.reverse_death');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']])['reason'];
        $patient = Patient::query()->findOrFail($patientId);

        return response()->json(['data' => $this->present($this->deaths->reverse($patient, $reason, $request->user()), $request)]);
    }

    /** The cause of death is clinical text: shown only to readers of clinical notes. */
    private function present(DeathRecord $r, Request $request): array
    {
        return ['id' => $r->id, 'patient_id' => $r->patient_id, 'facility_id' => $r->facility_id, 'died_at' => $r->died_at, 'place' => $r->place,
            'cause_of_death' => $request->user()->can('clinical-notes.view') ? $r->cause_of_death : null, 'certified_by' => $r->certified_by,
            'status' => $r->reversed_at ? 'reversed' : 'standing', 'effects' => $r->effects, 'reversed_at' => $r->reversed_at, 'reversal_reason' => $r->reversal_reason, 'recorded_at' => $r->created_at];
    }
}
