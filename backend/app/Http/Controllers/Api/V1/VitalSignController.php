<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\VitalSign;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\EncounterService;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\PatientAccess;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class VitalSignController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ClinicalAccess $access,
        private readonly EncounterService $encounters,
        private readonly PatientAccess $patientAccess,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Plausibility limits reject impossible entries (typos such as a pulse of 720). They are NOT clinical
     * reference ranges and nothing here flags a reading as normal or abnormal: that needs clinically
     * validated, age-specific rules.
     */
    public function store(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'vitals.record', true);
        $this->encounters->assertOpen($encounter);
        $data = $request->validate([
            'recorded_at' => ['nullable', 'date', 'before_or_equal:+5 minutes', 'after_or_equal:-7 days'],
            'temperature_c' => ['nullable', 'numeric', 'between:25,45'], 'pulse_bpm' => ['nullable', 'integer', 'between:20,300'],
            'respiratory_rate' => ['nullable', 'integer', 'between:3,80'],
            'systolic_mmhg' => ['nullable', 'integer', 'between:40,300', 'required_with:diastolic_mmhg'],
            'diastolic_mmhg' => ['nullable', 'integer', 'between:20,200', 'lt:systolic_mmhg', 'required_with:systolic_mmhg'],
            'spo2_percent' => ['nullable', 'integer', 'between:30,100'], 'weight_kg' => ['nullable', 'numeric', 'between:0.3,500'],
            'height_cm' => ['nullable', 'numeric', 'between:20,260'], 'glucose_mmol_l' => ['nullable', 'numeric', 'between:0.5,60'],
            'pain_score' => ['nullable', 'integer', 'between:0,10'], 'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $measurements = collect($data)->except(['recorded_at', 'notes'])->filter(fn ($v) => $v !== null);
        abort_if($measurements->isEmpty(), 422, 'Record at least one measurement.');

        $data['recorded_at'] = $data['recorded_at'] ?? now();   // an explicit null must not override the default
        $vital = new VitalSign($data + ['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'recorded_by' => $request->user()->id]);
        $vital->save();

        return response()->json(['data' => $this->present($vital)], 201);
    }

    /** Vital-sign history for a patient, limited to encounters at the caller's facilities (or break-glass). */
    public function forPatient(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('clinical-notes.view');
        $patient = Patient::query()->findOrFail($patientId);
        $query = VitalSign::query()->where('patient_id', $patient->id)->where('entered_in_error', false)->orderByDesc('recorded_at')->limit(200);
        $ids = $this->tenant->membership()->accessibleFacilityIds();
        $viaBreakGlass = false;
        if ($ids !== null) {
            $query->whereIn('encounter_id', Encounter::query()->whereIn('facility_id', $ids)->where('patient_id', $patient->id)->select('id'));
            if ($this->patientAccess->hasBreakGlass($request->user(), $patient)) {
                $query = VitalSign::query()->where('patient_id', $patient->id)->where('entered_in_error', false)->orderByDesc('recorded_at')->limit(200);
                $viaBreakGlass = true;
            }
        }
        $this->audit->record($viaBreakGlass ? 'vital_signs.viewed_break_glass' : 'vital_signs.viewed', ['entity_type' => 'patient', 'entity_id' => $patient->id]);

        return response()->json(['data' => $query->get()->map(fn ($v) => $this->present($v))]);
    }

    /** Readings are never edited or deleted: a wrong one is marked entered-in-error with a reason. */
    public function markError(Request $request, string $id): JsonResponse
    {
        $vital = VitalSign::query()->findOrFail($id);
        $this->access->encounter($request->user(), $vital->encounter_id, 'vitals.record', true);
        abort_if($vital->entered_in_error, 422, 'Already marked as entered in error.');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];
        $vital->fill(['entered_in_error' => true, 'error_reason' => $reason])->save();

        return response()->json(['data' => $this->present($vital)]);
    }

    private function present(VitalSign $v): array
    {
        $bmi = ($v->weight_kg && $v->height_cm) ? round($v->weight_kg / (($v->height_cm / 100) ** 2), 1) : null;

        return $v->toArray() + ['bmi' => $bmi];
    }
}
