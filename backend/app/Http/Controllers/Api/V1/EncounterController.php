<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\ClinicalNote;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\EncounterDiagnosis;
use App\Modules\Clinical\Models\Prescription;
use App\Modules\Clinical\Models\Referral;
use App\Modules\Clinical\Models\VitalSign;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\ClinicalNoteService;
use App\Modules\Clinical\Services\EncounterService;
use App\Modules\Operations\Services\EmergencyVisitRecord;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class EncounterController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ClinicalAccess $access,
        private readonly EncounterService $encounters,
        private readonly ClinicalNoteService $notes,
        private readonly AuditLogger $audit,
    ) {}

    /** Metadata only: no clinical text in lists. */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('clinical-notes.view');
        $data = $request->validate(['patient_id' => ['nullable', 'string'], 'status' => ['nullable', Rule::in(['open', 'completed', 'cancelled'])], 'facility_id' => ['nullable', 'string']]);
        $query = Encounter::query()->orderByDesc('started_at');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }
        foreach (['patient_id', 'status', 'facility_id'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }
        $page = $query->cursorPaginate(50);
        $page->through(fn (Encounter $e) => $this->meta($e));

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $data = $request->validate([
            'patient_id' => ['required', 'string'],
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'department_id' => ['nullable', Rule::exists('departments', 'id')->where('organization_id', $this->tenant->id())],
            'appointment_id' => ['nullable', 'string'],
            'type' => ['sometimes', Rule::in(['outpatient', 'inpatient', 'emergency', 'telemedicine'])],
            'attending_membership_id' => ['nullable', Rule::exists('organization_memberships', 'id')->where('organization_id', $this->tenant->id())->where('status', 'active')],
            'chief_complaint' => ['nullable', 'string', 'max:2000'],
            'presenting_symptoms' => ['nullable', 'string', 'max:4000'],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);

        if (! empty($data['attending_membership_id'])) {
            $this->access->assertMembershipAtFacility($data['attending_membership_id'], $data['facility_id']);
        }
        // Doctors attend their own encounters by default.
        $attending = $data['attending_membership_id'] ?? ($request->user()->can('diagnoses.modify') ? $this->tenant->membership()->id : null);
        unset($data['attending_membership_id']);
        $encounter = $this->encounters->start($data, $request->user(), $attending);
        $this->audit->record('encounter.started', ['entity_type' => 'encounter', 'entity_id' => $encounter->id, 'facility_id' => $encounter->facility_id]);

        return response()->json(['data' => $this->detail($encounter)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        [$encounter, $mode] = $this->access->encounter($request->user(), $id, 'clinical-notes.view');
        $this->audit->record($mode === 'break_glass' ? 'encounter.viewed_break_glass' : 'encounter.viewed', [
            'entity_type' => 'encounter', 'entity_id' => $encounter->id, 'facility_id' => $encounter->facility_id, 'changes' => ['access' => $mode]]);

        return response()->json(['data' => $this->detail($encounter) + ['access_mode' => $mode]]);
    }

    public function complete(Request $request, string $id): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $id, 'encounters.manage', true);
        $data = $request->validate([
            'disposition' => ['required', Rule::in(['discharged', 'admitted', 'referred', 'deceased', 'left_ama', 'follow_up'])],
            'follow_up_instructions' => ['nullable', 'string', 'max:2000'],
            'died_at' => ['required_if:disposition,deceased', 'nullable', 'date'], 'cause_of_death' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($data['disposition'] === 'deceased') {
            abort_unless($request->user()->can('clinical-notes.sign'), 403, 'Only a doctor can record a death.');
        }
        $this->notInEmergency($encounter);
        $done = \Illuminate\Support\Facades\DB::transaction(function () use ($encounter, $data, $request) {
            $done = $this->encounters->complete($encounter, $data['disposition'], $data['follow_up_instructions'] ?? null);
            if ($data['disposition'] === 'deceased') {
                app(\App\Modules\Clinical\Services\DeathService::class)->record(\App\Modules\Patients\Models\Patient::query()->findOrFail($encounter->patient_id), \Illuminate\Support\Carbon::parse($data['died_at']),
                    $encounter->type === 'emergency' ? 'ed' : 'clinic', $encounter->facility_id, $data['cause_of_death'] ?? null, $request->user(), ['encounter_id' => $encounter->id]);
            }

            return $done;
        });

        return response()->json(['data' => $this->detail($done)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $id, 'encounters.manage', true);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];
        $this->notInEmergency($encounter);

        return response()->json(['data' => $this->detail($this->encounters->cancel($encounter, $reason))]);
    }

    /** While the patient is in the emergency department the visit ends there, together with where the patient goes. */
    private function notInEmergency(Encounter $encounter): void
    {
        if (EmergencyVisitRecord::holds($encounter->id)) {
            throw new \App\Modules\Operations\Exceptions\OperationsException('in_emergency', 'This patient is still in the emergency department. The visit ends there, when they leave.', 409);
        }
    }

    private function meta(Encounter $e): array
    {
        return ['id' => $e->id, 'patient_id' => $e->patient_id, 'facility_id' => $e->facility_id, 'department_id' => $e->department_id,
            'appointment_id' => $e->appointment_id, 'attending_membership_id' => $e->attending_membership_id, 'type' => $e->type,
            'status' => $e->status, 'started_at' => $e->started_at, 'ended_at' => $e->ended_at, 'disposition' => $e->disposition];
    }

    private function detail(Encounter $e): array
    {
        return $this->meta($e) + [
            'chief_complaint' => $e->chief_complaint, 'presenting_symptoms' => $e->presenting_symptoms, 'in_emergency' => $e->type === 'emergency' && EmergencyVisitRecord::holds($e->id),
            'follow_up_instructions' => $e->follow_up_instructions,
            'diagnoses' => EncounterDiagnosis::query()->where('encounter_id', $e->id)->where('status', '!=', 'entered_in_error')->get(),
            'vital_signs' => VitalSign::query()->where('encounter_id', $e->id)->where('entered_in_error', false)->orderBy('recorded_at')->get(),
            'notes' => ClinicalNote::query()->where('encounter_id', $e->id)->get()->map(fn (ClinicalNote $n) => $this->noteHeader($n)),
            'prescriptions' => Prescription::query()->where('encounter_id', $e->id)->with('items')->get(),
            'referrals' => Referral::query()->where('encounter_id', $e->id)->get(),
        ];
    }

    private function noteHeader(ClinicalNote $n): array
    {
        $latest = $this->notes->latest($n);

        return ['id' => $n->id, 'type' => $n->type, 'author_user_id' => $n->author_user_id, 'latest_version_no' => $latest->version_no,
            'signed' => $this->notes->isSigned($latest), 'created_at' => $n->created_at];
    }
}
