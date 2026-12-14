<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\ClinicalDocuments;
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
        private readonly ClinicalDocuments $documents,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'prescriptions.write', true);
        $data = $request->validate($this->rules());
        $prescription = $this->prescriptions->issue($encounter, $data['items'], $request->user(), $data['allergy_override_reason'] ?? null,
            $data['dispensing_facility_id'] ?? null, $data['duplicate_override_reason'] ?? null, null, $this->opts($data));

        return response()->json(['data' => $prescription->load('items')], 201);
    }

    /** Replace a prescription: the original is cancelled and a linked new one issued, atomically. Only the prescriber can do it. */
    public function revise(Request $request, string $id): JsonResponse
    {
        $original = Prescription::query()->findOrFail($id);
        $this->access->encounter($request->user(), $original->encounter_id, 'prescriptions.write', true);
        abort_unless($original->prescriber_user_id === $request->user()->id, 403, 'Only the prescriber can revise a prescription.');
        $data = $request->validate($this->rules() + ['reason' => ['required', 'string', 'min:5', 'max:450']]);
        $new = $this->prescriptions->revise($original, $data['items'], $request->user(), $data['reason'], $data['allergy_override_reason'] ?? null,
            $data['dispensing_facility_id'] ?? $original->dispensing_facility_id, $data['duplicate_override_reason'] ?? null, $this->opts($data));

        return response()->json(['data' => $new->load('items')], 201);
    }

    /** The next supply of a prescription that carries repeats. Needs the prescribing or the pharmacy role at the facility it was sent to. */
    public function repeat(Request $request, string $id): JsonResponse
    {
        abort_unless(Gate::any(['prescriptions.write', 'pharmacy.manage']), 403);
        $previous = Prescription::query()->with('items')->findOrFail($id);
        $encounter = Encounter::query()->findOrFail($previous->encounter_id);
        abort_unless($this->tenant->membership()->canAccessFacility($previous->dispensing_facility_id ?? $encounter->facility_id), 404);
        $data = $request->validate(['allergy_override_reason' => ['nullable', 'string', 'max:1000'], 'interaction_override_reason' => ['nullable', 'string', 'max:1000']]);

        return response()->json(['data' => $this->prescriptions->repeat($previous, $request->user(), $data['allergy_override_reason'] ?? null, $data['interaction_override_reason'] ?? null)->load('items')], 201);
    }

    /** @return array{repeats_allowed: int, repeat_interval_days: ?int, interaction_override_reason: ?string} */
    private function opts(array $data): array
    {
        return ['repeats_allowed' => (int) ($data['repeats_allowed'] ?? 0), 'repeat_interval_days' => $data['repeat_interval_days'] ?? null, 'interaction_override_reason' => $data['interaction_override_reason'] ?? null];
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $prescription = Prescription::query()->with('items')->findOrFail($id);
        [$encounter, $mode] = $this->access->encounter($request->user(), $prescription->encounter_id, 'prescriptions.view');
        $this->audit->record('prescription.viewed', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
            'facility_id' => $encounter->facility_id, 'changes' => ['access' => $mode]]);

        return response()->json(['data' => $prescription]);
    }

    /** The prescription slip as data (number, validity, prescriber, items). Layout and PDF are the client's job. */
    public function document(Request $request, string $id): JsonResponse
    {
        $prescription = Prescription::query()->with('items')->findOrFail($id);
        [$encounter, $mode] = $this->access->encounter($request->user(), $prescription->encounter_id, 'prescriptions.view');
        $this->audit->record('prescription.document_viewed', ['entity_type' => 'prescription', 'entity_id' => $prescription->id,
            'facility_id' => $encounter->facility_id, 'changes' => ['access' => $mode]]);

        return response()->json(['data' => $this->documents->prescription($prescription)]);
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

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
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
            'duplicate_override_reason' => ['nullable', 'string', 'max:1000'], 'interaction_override_reason' => ['nullable', 'string', 'max:1000'],
            'repeats_allowed' => ['sometimes', 'integer', 'between:0,11'], 'repeat_interval_days' => ['nullable', 'integer', 'between:7,180'],
            'dispensing_facility_id' => ['nullable', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
        ];
    }
}
