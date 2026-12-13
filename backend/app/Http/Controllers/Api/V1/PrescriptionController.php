<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\Referral;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\PrescriptionService;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class PrescriptionController extends Controller
{
    private const ROUTES = ['oral', 'iv', 'im', 'sc', 'topical', 'inhaled', 'rectal', 'sublingual', 'ophthalmic', 'otic', 'nasal', 'other'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ClinicalAccess $access,
        private readonly PrescriptionService $prescriptions,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'prescriptions.write', true);
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.medication_name' => ['required', 'string', 'max:255'],
            'items.*.medication_id' => ['nullable', Rule::exists('medications', 'id')->where('organization_id', $this->tenant->id())->where('is_active', true)],
            'items.*.dose' => ['required', 'string', 'max:100'],
            'items.*.route' => ['required', Rule::in(self::ROUTES)],
            'items.*.frequency' => ['required', 'string', 'max:100'],
            'items.*.duration_days' => ['nullable', 'integer', 'between:1,365'],
            'items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'items.*.instructions' => ['nullable', 'string', 'max:500'],
            'allergy_override_reason' => ['nullable', 'string', 'max:1000'],
            'dispensing_facility_id' => ['nullable', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
        ]);
        $prescription = $this->prescriptions->issue($encounter, $data['items'], $request->user(), $data['allergy_override_reason'] ?? null, $data['dispensing_facility_id'] ?? null);

        return response()->json(['data' => $prescription->load('items')], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $prescription = Prescription::query()->with('items')->findOrFail($id);
        [$encounter, $mode] = $this->access->encounter($request->user(), $prescription->encounter_id, 'prescriptions.view');
        $this->audit->record('prescription.viewed', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
            'facility_id' => $encounter->facility_id, 'changes' => ['access' => $mode]]);

        return response()->json(['data' => $prescription]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $prescription = Prescription::query()->findOrFail($id);
        $this->access->encounter($request->user(), $prescription->encounter_id, 'prescriptions.write', true);
        abort_unless($prescription->prescriber_user_id === $request->user()->id, 403, 'Only the prescriber can cancel a prescription.');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];

        return response()->json(['data' => $this->prescriptions->cancel($prescription, $reason)->load('items')]);
    }

    public function forPatient(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('prescriptions.view');
        $patient = Patient::query()->findOrFail($patientId);
        $query = Prescription::query()->where('patient_id', $patient->id)->with('items')->orderByDesc('created_at')->limit(100);
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('encounter_id', Encounter::query()->whereIn('facility_id', $ids)->select('id'));
        }

        return response()->json(['data' => $query->get()]);
    }

    // ---- referrals ----

    public function refer(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'referrals.manage', true);
        $data = $request->validate([
            'to_facility_id' => ['nullable', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'to_name' => ['required_without:to_facility_id', 'nullable', 'string', 'max:255'],
            'specialty' => ['nullable', 'string', 'max:100'],
            'urgency' => ['sometimes', Rule::in(['routine', 'urgent', 'emergency'])],
            'reason' => ['required', 'string', 'min:5', 'max:4000'],
        ]);
        $referral = Referral::query()->create($data + ['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id,
            'status' => 'issued', 'created_by' => $request->user()->id]);

        return response()->json(['data' => $referral], 201);
    }

    public function updateReferral(Request $request, string $id): JsonResponse
    {
        $referral = Referral::query()->findOrFail($id);
        $this->access->encounter($request->user(), $referral->encounter_id, 'referrals.manage', true);
        $status = $request->validate(['status' => ['required', Rule::in(['accepted', 'completed', 'cancelled'])]])['status'];
        abort_if(in_array($referral->status, ['completed', 'cancelled'], true), 422, 'This referral is closed.');
        $referral->update(['status' => $status]);

        return response()->json(['data' => $referral]);
    }
}
