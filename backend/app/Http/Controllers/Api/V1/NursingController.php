<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Clinical\Exceptions\ClinicalException;
use App\Modules\Clinical\Models\CarePlan;
use App\Modules\Clinical\Models\CarePlanTask;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\MedicationAdministration;
use App\Modules\Clinical\Models\NursingHandover;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\PrescriptionItem;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Identity\Models\OrganizationMembership;
use App\Modules\Patients\Models\Patient;
use App\Modules\Patients\Services\PatientAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class NursingController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly ClinicalAccess $access, private readonly PatientAccess $patientAccess) {}

    // ---------------------------------------------------------------- care plans and tasks

    public function carePlans(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('clinical-notes.view');
        $patient = Patient::query()->findOrFail($patientId);
        $encounterIds = $this->visibleEncounterIds($request, $patient);

        return response()->json(['data' => CarePlan::query()->where('patient_id', $patient->id)
            ->when($encounterIds !== null, fn ($q) => $q->whereIn('encounter_id', $encounterIds))->latest()->get()->map(fn ($p) => $p->toArray() + [
            'tasks' => CarePlanTask::query()->where('care_plan_id', $p->id)->orderBy('due_at')->get()])]);
    }

    public function createCarePlan(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'nursing.manage', true);
        $data = $request->validate(['title' => ['required', 'string', 'max:255'], 'goals' => ['nullable', 'string', 'max:4000']]);

        return response()->json(['data' => CarePlan::query()->create($data + ['patient_id' => $encounter->patient_id, 'encounter_id' => $encounter->id,
            'status' => 'active', 'created_by' => $request->user()->id])], 201);
    }

    public function addTask(Request $request, string $id): JsonResponse
    {
        $plan = $this->writablePlan($request, $id);
        abort_unless($plan->status === 'active', 422, 'The care plan is not active.');
        $data = $request->validate([
            'description' => ['required', 'string', 'max:500'], 'due_at' => ['nullable', 'date'],
            'assigned_to_membership_id' => ['nullable', Rule::exists('organization_memberships', 'id')->where('organization_id', $this->tenant->id())],
        ]);
        if (isset($data['assigned_to_membership_id'])) {
            $this->access->assertMembershipAtFacility($data['assigned_to_membership_id'], Encounter::query()->findOrFail($plan->encounter_id)->facility_id);
        }
        $assignee = isset($data['assigned_to_membership_id']) ? OrganizationMembership::query()->find($data['assigned_to_membership_id'])->user_id : null;

        return response()->json(['data' => CarePlanTask::query()->create(['care_plan_id' => $plan->id, 'description' => $data['description'],
            'due_at' => $data['due_at'] ?? null, 'assigned_to' => $assignee, 'status' => 'pending'])], 201);
    }

    public function finishTask(Request $request, string $taskId): JsonResponse
    {
        $task = CarePlanTask::query()->findOrFail($taskId);
        $this->writablePlan($request, $task->care_plan_id);
        $status = $request->validate(['status' => ['required', Rule::in(['done', 'skipped'])]])['status'];
        abort_unless($task->status === 'pending', 422, 'This task is already closed.');
        $task->update(['status' => $status, 'completed_at' => now(), 'completed_by' => $request->user()->id]);

        return response()->json(['data' => $task]);
    }

    // ---------------------------------------------------------------- handover

    /** Shift handover (SBAR text). Append-only. */
    public function handover(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'nursing.manage', true);
        $data = $request->validate([
            'summary' => ['required', 'string', 'min:10', 'max:8000'],
            'to_membership_id' => ['nullable', Rule::exists('organization_memberships', 'id')->where('organization_id', $this->tenant->id())],
        ]);
        if (isset($data['to_membership_id'])) {
            $this->access->assertMembershipAtFacility($data['to_membership_id'], $encounter->facility_id);
        }
        $to = isset($data['to_membership_id']) ? OrganizationMembership::query()->find($data['to_membership_id'])->user_id : null;
        $handover = NursingHandover::query()->create(['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id,
            'from_user_id' => $request->user()->id, 'to_user_id' => $to, 'summary' => $data['summary']]);

        return response()->json(['data' => $handover->only(['id', 'encounter_id', 'from_user_id', 'to_user_id', 'created_at'])], 201);
    }

    // ---------------------------------------------------------------- medication administration record (MAR)

    public function administer(Request $request, string $itemId): JsonResponse
    {
        $item = PrescriptionItem::query()->findOrFail($itemId);
        $prescription = Prescription::query()->findOrFail($item->prescription_id);
        $this->access->encounter($request->user(), $prescription->encounter_id, 'nursing.manage', true);
        if (in_array($prescription->status, ['cancelled', 'rejected'], true)) {
            throw new ClinicalException('prescription_not_active', "A {$prescription->status} prescription cannot be administered.", 409);
        }

        return response()->json(['data' => $this->recordAdministration($request, $item, $prescription, null)], 201);
    }

    /** A wrong entry is corrected by a NEW entry that replaces it; the original stays on record. */
    public function correct(Request $request, string $id): JsonResponse
    {
        $original = MedicationAdministration::query()->findOrFail($id);
        $item = PrescriptionItem::query()->findOrFail($original->prescription_item_id);
        $prescription = Prescription::query()->findOrFail($item->prescription_id);
        $this->access->encounter($request->user(), $prescription->encounter_id, 'nursing.manage', true);
        $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);   // every correction is justified

        try {
            $entry = DB::transaction(function () use ($request, $item, $prescription, $original) {
                // Serialise concurrent corrections of the same entry; a unique index on corrects_id is the backstop.
                MedicationAdministration::query()->whereKey($original->id)->lockForUpdate()->first();
                if (MedicationAdministration::query()->where('corrects_id', $original->id)->exists()) {
                    throw new ClinicalException('already_corrected', 'This entry has already been corrected.', 409);
                }

                return $this->recordAdministration($request, $item, $prescription, $original->id);
            });
        } catch (UniqueConstraintViolationException) {
            throw new ClinicalException('already_corrected', 'This entry has already been corrected.', 409);
        }

        return response()->json(['data' => $entry], 201);
    }

    public function mar(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('clinical-notes.view');
        $patient = Patient::query()->findOrFail($patientId);
        $encounterIds = $this->visibleEncounterIds($request, $patient);
        $entries = MedicationAdministration::query()->where('patient_id', $patient->id)
            ->when($encounterIds !== null, fn ($q) => $q->whereIn('prescription_item_id', PrescriptionItem::query()
                ->whereIn('prescription_id', Prescription::query()->whereIn('encounter_id', $encounterIds)->select('id'))->select('id')))
            ->orderByDesc('administered_at')->limit(200)->get();
        $superseded = $entries->pluck('corrects_id')->filter()->all();

        return response()->json(['data' => $entries->map(fn ($e) => $e->toArray() + ['superseded' => in_array($e->id, $superseded, true)])]);
    }

    // ---------------------------------------------------------------- internals

    private function recordAdministration(Request $request, PrescriptionItem $item, Prescription $prescription, ?string $corrects): MedicationAdministration
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['given', 'held', 'refused', 'missed'])],
            'dose_given' => ['required_if:status,given', 'nullable', 'string', 'max:100'],
            'administered_at' => ['nullable', 'date', 'before_or_equal:+5 minutes'],
            'reason' => ['required_unless:status,given', 'nullable', 'string', 'max:500'],
            'witness_membership_id' => ['nullable', Rule::exists('organization_memberships', 'id')->where('organization_id', $this->tenant->id())],
        ]);
        $witness = null;
        if (isset($data['witness_membership_id'])) {
            $membership = OrganizationMembership::query()->with('user')->find($data['witness_membership_id']);
            $encounterFacility = Encounter::query()->findOrFail($prescription->encounter_id)->facility_id;
            // The witness must be an active clinician at this facility, and a different person.
            $this->access->assertMembershipAtFacility($membership->id, $encounterFacility);
            abort_unless($membership->user->can('nursing.manage'), 422, 'The witness must be a nursing or clinical staff member.');
            $witness = $membership->user_id;
        }
        abort_if($witness === $request->user()->id, 422, 'The witness must be a different person.');

        return MedicationAdministration::query()->create([
            'prescription_item_id' => $item->id, 'patient_id' => $prescription->patient_id, 'status' => $data['status'],
            'dose_given' => $data['dose_given'] ?? null, 'administered_at' => $data['administered_at'] ?? now(),
            'administered_by' => $request->user()->id, 'witnessed_by' => $witness, 'reason' => $data['reason'] ?? null, 'corrects_id' => $corrects,
        ]);
    }

    private function writablePlan(Request $request, string $planId): CarePlan
    {
        $plan = CarePlan::query()->findOrFail($planId);
        abort_unless($plan->encounter_id, 422, 'The care plan has no encounter.');
        $this->access->encounter($request->user(), $plan->encounter_id, 'nursing.manage', true);

        return $plan;
    }

    /**
     * Encounters of this patient the caller may read: those at the caller's facilities. Returns null for 'no
     * restriction' (organization-wide role, or an active break-glass grant for this patient) and aborts with
     * 404 when the caller has no relationship at all. Nursing data is never returned across facilities.
     *
     * @return array<int,string>|null
     */
    private function visibleEncounterIds(Request $request, Patient $patient): ?array
    {
        $facilityIds = $this->tenant->membership()->accessibleFacilityIds();
        if ($facilityIds === null || $this->patientAccess->hasBreakGlass($request->user(), $patient)) {
            return null;
        }
        $ids = Encounter::query()->where('patient_id', $patient->id)->whereIn('facility_id', $facilityIds)->pluck('id')->all();
        abort_if($ids === [], 404);

        return $ids;
    }
}
