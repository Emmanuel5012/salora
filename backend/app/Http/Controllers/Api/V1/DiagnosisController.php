<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\DiagnosisCatalogue;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\EncounterDiagnosis;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\EncounterService;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class DiagnosisController extends Controller
{
    private const STATUSES = ['active', 'ruled_out', 'resolved', 'entered_in_error'];

    public function __construct(
        private readonly ClinicalAccess $access,
        private readonly EncounterService $encounters,
        private readonly TenantContext $tenant,
        private readonly AuditLogger $audit,
    ) {}

    /** Search the diagnosis code catalogue (ICD-10 today; `system` allows ICD-11 alongside). */
    public function catalogue(Request $request): JsonResponse
    {
        Gate::authorize('diagnoses.view');
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100'], 'system' => ['nullable', Rule::in(['icd10', 'icd11'])]]);
        $q = addcslashes($data['q'], '%_\\');

        return response()->json(['data' => DiagnosisCatalogue::query()->where('is_active', true)
            ->when($data['system'] ?? null, fn ($x, $s) => $x->where('system', $s))
            ->where(fn ($x) => $x->where('code', 'like', "{$q}%")->orWhere('title', 'like', "%{$q}%"))
            ->orderBy('code')->limit(25)->get(['id', 'system', 'code', 'title', 'source'])]);
    }

    /** The diagnoses of one encounter. Entered-in-error ones are hidden unless asked for. */
    public function forEncounter(Request $request, string $encounterId): JsonResponse
    {
        [$encounter, $mode] = $this->access->encounter($request->user(), $encounterId, 'diagnoses.view');
        $withErrors = $request->boolean('include_errors');
        $this->audit->record('diagnoses.viewed', ['entity_type' => 'encounter', 'entity_id' => $encounter->id, 'facility_id' => $encounter->facility_id, 'changes' => ['access' => $mode]]);

        return response()->json(['data' => EncounterDiagnosis::query()->where('encounter_id', $encounter->id)
            ->when(! $withErrors, fn ($q) => $q->where('status', '!=', 'entered_in_error'))
            ->orderByDesc('is_primary')->orderBy('id')->get()]);
    }

    /**
     * A patient's diagnoses across encounters, newest first, limited to the facilities the user works at.
     * `status` filters (default: everything except entered_in_error); `active=1` is the current problem list.
     */
    public function forPatient(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('diagnoses.view');
        $data = $request->validate(['status' => ['nullable', Rule::in(self::STATUSES)], 'active' => ['nullable', 'boolean']]);
        $patient = Patient::query()->findOrFail($patientId);
        $query = EncounterDiagnosis::query()->where('patient_id', $patient->id)->orderByDesc('created_at')->orderByDesc('id')->limit(200);
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('encounter_id', Encounter::query()->whereIn('facility_id', $ids)->select('id'));
        }
        if ($request->boolean('active')) {
            $query->where('status', 'active');
        } elseif (! empty($data['status'])) {
            $query->where('status', $data['status']);
        } else {
            $query->where('status', '!=', 'entered_in_error');
        }
        $this->audit->record('diagnoses.patient_history_viewed', ['entity_type' => 'patient', 'entity_id' => $patient->id]);

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'diagnoses.modify', true);
        $this->encounters->assertOpen($encounter);
        $data = $request->validate([
            'catalogue_id' => ['nullable', 'integer', Rule::exists('diagnosis_catalogue', 'id')->where('is_active', true)],
            'description' => ['required_without:catalogue_id', 'nullable', 'string', 'max:500'],
            'type' => ['sometimes', Rule::in(['provisional', 'confirmed', 'differential'])],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        $entry = ['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'type' => $data['type'] ?? 'provisional',
            'is_primary' => (bool) ($data['is_primary'] ?? false), 'status' => 'active', 'recorded_by' => $request->user()->id];
        if (! empty($data['catalogue_id'])) {
            $c = DiagnosisCatalogue::query()->findOrFail($data['catalogue_id']);
            $entry += ['catalogue_id' => $c->id, 'system' => $c->system, 'code' => $c->code, 'description' => $c->title];
        } else {
            $entry += ['system' => 'icd10', 'code' => null, 'description' => trim($data['description'])];   // free text, uncoded
        }

        $diagnosis = DB::transaction(function () use ($entry, $encounter) {
            // The same diagnosis cannot be active twice in one encounter (same code, or same wording for uncoded ones).
            $duplicate = EncounterDiagnosis::query()->where('encounter_id', $encounter->id)->where('status', 'active')
                ->when($entry['code'] !== null, fn ($q) => $q->where('system', $entry['system'])->where('code', $entry['code']),
                    fn ($q) => $q->whereNull('code')->whereRaw('lower(description) = ?', [mb_strtolower($entry['description'])]))->exists();
            if ($duplicate) {
                throw new ClinicalException('duplicate_diagnosis', 'This diagnosis is already recorded as active on this encounter.', 409);
            }
            if ($entry['is_primary']) {
                EncounterDiagnosis::query()->where('encounter_id', $encounter->id)->where('is_primary', true)->update(['is_primary' => false]);
            }

            return EncounterDiagnosis::query()->create($entry);
        });

        return response()->json(['data' => $diagnosis], 201);
    }

    /**
     * Change a diagnosis: its type, its status, or which one is primary. Nothing is deleted: a wrong entry is marked `entered_in_error` (with a reason) and then
     * stays on record, hidden from lists by default and never changeable again. Only an active diagnosis can be primary.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $diagnosis = EncounterDiagnosis::query()->findOrFail($id);
        [$encounter] = $this->access->encounter($request->user(), $diagnosis->encounter_id, 'diagnoses.modify', true);
        $this->encounters->assertOpen($encounter);
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'type' => ['sometimes', Rule::in(['provisional', 'confirmed', 'differential'])],
            'is_primary' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'min:5', 'max:500'],
        ]);

        return response()->json(['data' => DB::transaction(function () use ($diagnosis, $data, $request) {
            $diagnosis = EncounterDiagnosis::query()->whereKey($diagnosis->id)->lockForUpdate()->firstOrFail();
            if ($diagnosis->status === 'entered_in_error') {
                throw new ClinicalException('diagnosis_closed', 'A diagnosis entered in error cannot be changed.', 422);
            }
            $status = $data['status'] ?? $diagnosis->status;
            if ($status === 'entered_in_error' && empty($data['reason'])) {
                throw new ClinicalException('reason_required', 'Say why this diagnosis was entered in error.', 422);
            }
            $changes = array_intersect_key($data, array_flip(['type', 'status', 'is_primary']));
            if ($status !== 'active') {
                if (! empty($data['is_primary'])) {
                    throw new ClinicalException('not_active', 'Only an active diagnosis can be the primary one.', 422);
                }
                $changes['is_primary'] = false;
            }
            if (! empty($changes['is_primary'])) {
                EncounterDiagnosis::query()->where('encounter_id', $diagnosis->encounter_id)->where('id', '!=', $diagnosis->id)->where('is_primary', true)->update(['is_primary' => false]);
            }
            if ($status !== $diagnosis->status) {
                $changes += ['status_reason' => $data['reason'] ?? null, 'status_changed_by' => $request->user()->id, 'status_changed_at' => now()];
            }
            $diagnosis->update($changes);

            return $diagnosis;
        })]);
    }
}
