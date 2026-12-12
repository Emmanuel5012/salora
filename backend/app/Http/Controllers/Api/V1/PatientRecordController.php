<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Models\PatientAlert;
use App\Modules\Patients\Models\PatientConsent;
use App\Modules\Patients\Services\PatientAccess;
use App\Modules\Patients\Services\PatientService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Clinical history (allergies, conditions, alerts) and the administrative sub-records of a patient. */
class PatientRecordController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly PatientAccess $access,
        private readonly AuditLogger $audit,
        private readonly PatientService $patients,
    ) {}

    public function history(Request $request, string $id): JsonResponse
    {
        Gate::authorize('patient-history.view');   // no permission: 403. No care relationship: 404 (below).
        $patient = Patient::query()->findOrFail($id);
        $mode = $this->clinicalMode($request->user(), $patient);
        $this->audit->record($mode === 'break_glass' ? 'patient.history.viewed_break_glass' : 'patient.history.viewed',
            ['entity_type' => 'patient', 'entity_id' => $patient->id, 'facility_id' => $patient->registered_facility_id,
                'changes' => ['access' => $mode]]);

        return response()->json(['data' => [
            'access_mode' => $mode,
            'allergies' => $patient->allergies()->where('status', 'active')->get(),
            'conditions' => $patient->conditions()->orderByDesc('created_at')->get(),
            'alerts' => $patient->alerts()->where('is_active', true)->get(),
        ]]);
    }

    public function addAllergy(Request $request, string $id): JsonResponse
    {
        $patient = $this->writablePatient($request, $id);
        $data = $request->validate([
            'allergen' => ['required', 'string', 'max:255'], 'reaction' => ['nullable', 'string', 'max:255'],
            'severity' => ['sometimes', Rule::in(['mild', 'moderate', 'severe', 'life_threatening'])],
        ]);

        return response()->json(['data' => $patient->allergies()->create($data + ['recorded_by' => $request->user()->id])], 201);
    }

    public function addCondition(Request $request, string $id): JsonResponse
    {
        $patient = $this->writablePatient($request, $id);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'icd10_code' => ['nullable', 'string', 'max:10', 'regex:/^[A-Z][0-9]{2}(\.[0-9A-Z]{1,4})?$/'],
            'status' => ['sometimes', Rule::in(['active', 'chronic', 'resolved'])], 'onset_date' => ['nullable', 'date', 'before_or_equal:today'],
        ]);

        return response()->json(['data' => $patient->conditions()->create($data + ['recorded_by' => $request->user()->id])], 201);
    }

    public function addAlert(Request $request, string $id): JsonResponse
    {
        $patient = $this->writablePatient($request, $id);
        $data = $request->validate([
            'type' => ['required', Rule::in(['clinical', 'safety', 'administrative'])],
            'severity' => ['sometimes', Rule::in(['info', 'warning', 'critical'])], 'message' => ['required', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $patient->alerts()->create($data + ['created_by' => $request->user()->id])], 201);
    }

    public function resolveAlert(Request $request, string $id, string $alertId): JsonResponse
    {
        $patient = $this->writablePatient($request, $id);
        $alert = PatientAlert::query()->where('patient_id', $patient->id)->findOrFail($alertId);
        $alert->forceFill(['is_active' => false, 'resolved_at' => now()])->save();

        return response()->json(['data' => $alert]);
    }

    public function addContact(Request $request, string $id): JsonResponse
    {
        Gate::authorize('patients.update');
        $patient = Patient::query()->findOrFail($id);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['self', 'next_of_kin', 'emergency'])], 'name' => ['nullable', 'string', 'max:255'],
            'relationship' => ['nullable', 'string', 'max:50'], 'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'], 'is_primary' => ['sometimes', 'boolean'],
        ]);
        $contact = $this->patients->newContact($patient, $data);
        $this->patients->syncPrimaryPhone($patient);

        return response()->json(['data' => $contact], 201);
    }

    public function addAddress(Request $request, string $id): JsonResponse
    {
        Gate::authorize('patients.update');
        $patient = Patient::query()->findOrFail($id);
        $data = $request->validate([
            'type' => ['sometimes', Rule::in(['home', 'work', 'other'])], 'line' => ['required', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'], 'lga' => ['nullable', 'string', 'max:100'], 'state' => ['nullable', 'string', 'max:100'],
            'country_code' => ['sometimes', 'string', 'size:2'],
        ]);

        return response()->json(['data' => $patient->addresses()->create($data)], 201);
    }

    public function addGuardian(Request $request, string $id): JsonResponse
    {
        Gate::authorize('patients.update');
        $patient = Patient::query()->findOrFail($id);
        $data = $request->validate([
            'guardian_name' => ['required', 'string', 'max:255'], 'relationship' => ['required', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:30'], 'is_legal_guardian' => ['sometimes', 'boolean'],
            'guardian_patient_id' => ['nullable', 'string', 'exists:patients,id'],
        ]);

        return response()->json(['data' => $patient->guardians()->create($data)], 201);
    }

    public function recordConsent(Request $request, string $id): JsonResponse
    {
        Gate::authorize('patients.update');
        $patient = Patient::query()->findOrFail($id);
        $data = $request->validate([
            'type' => ['required', Rule::in(['treatment', 'data_sharing', 'research', 'marketing', 'cross_facility_access'])],
            'granted' => ['required', 'boolean'], 'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $consent = $patient->consents()->create($data + ['granted_at' => $data['granted'] ? now() : null, 'recorded_by' => $request->user()->id]);

        return response()->json(['data' => $consent], 201);
    }

    public function revokeConsent(Request $request, string $id, string $consentId): JsonResponse
    {
        Gate::authorize('patients.update');
        $patient = Patient::query()->findOrFail($id);
        $consent = PatientConsent::query()->where('patient_id', $patient->id)->findOrFail($consentId);
        abort_if($consent->revoked_at !== null, 422, 'This consent was already revoked.');
        $consent->forceFill(['revoked_at' => now(), 'granted' => false])->save();

        return response()->json(['data' => $consent]);
    }

    private function clinicalMode(User $user, Patient $patient): string
    {
        $mode = $this->access->clinicalAccess($user, $this->tenant->membership(), $patient);
        // 404, not 403: a patient the user has no care relationship with is not visible to them.
        abort_if($mode === null, 404);

        return $mode;
    }

    /** Clinical writes require a genuine care relationship; break-glass is read-only. */
    private function writablePatient(Request $request, string $id): Patient
    {
        Gate::authorize('patient-history.manage');
        $patient = Patient::query()->findOrFail($id);
        abort_unless($this->clinicalMode($request->user(), $patient) === 'normal', 403, 'Emergency access is read-only.');
        abort_if($patient->status === 'merged', 422, 'Edit the surviving patient record.');

        return $patient;
    }
}
