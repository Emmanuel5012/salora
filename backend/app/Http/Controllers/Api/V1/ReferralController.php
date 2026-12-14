<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\Referral;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\ClinicalDocuments;
use App\Modules\Clinical\Services\ReferralService;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Referrals. Lists carry metadata only; the reason and outcome (clinical text) are returned by show/letter, which are audited.
 * The receiving facility sees the referral addressed to it (reason, the patient's name and MRN, the active diagnoses on the letter) and nothing else of the encounter.
 */
class ReferralController extends Controller
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ClinicalAccess $access,
        private readonly ReferralService $referrals,
        private readonly ClinicalDocuments $documents,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'referrals.manage', true);
        $data = $request->validate([
            'to_facility_id' => ['nullable', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'to_name' => ['required_without:to_facility_id', 'nullable', 'string', 'max:255'],
            'specialty' => ['nullable', 'string', 'max:100'],
            'urgency' => ['sometimes', Rule::in(['routine', 'urgent', 'emergency'])],
            'reason' => ['required', 'string', 'min:5', 'max:4000'],
        ]);

        return response()->json(['data' => $this->referrals->issue($encounter, $data, $request->user())], 201);
    }

    /** Referrals this user's facilities have sent (`outgoing`, default) or been sent (`incoming`). */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('referrals.manage');
        $data = $request->validate(['direction' => ['sometimes', Rule::in(['outgoing', 'incoming'])], 'status' => ['nullable', Rule::in(['issued', 'accepted', 'declined', 'completed', 'cancelled'])]]);
        $direction = $data['direction'] ?? 'outgoing';
        $ids = $this->tenant->membership()->accessibleFacilityIds();   // null = every facility of the organization

        $query = Referral::query()->orderByDesc('created_at')->orderByDesc('id');
        if ($direction === 'incoming') {
            $ids === null ? $query->whereNotNull('to_facility_id') : $query->whereIn('to_facility_id', $ids);
        } elseif ($ids !== null) {
            $query->whereIn('encounter_id', Encounter::query()->whereIn('facility_id', $ids)->select('id'));
        }
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        $page = $query->cursorPaginate(50);
        $page->through(fn (Referral $r) => $this->meta($r, withPatient: $direction === 'incoming'));

        return response()->json($page);
    }

    public function forPatient(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('clinical-notes.view');
        $patient = Patient::query()->findOrFail($patientId);
        $query = Referral::query()->where('patient_id', $patient->id)->orderByDesc('created_at')->limit(100);
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('encounter_id', Encounter::query()->whereIn('facility_id', $ids)->select('id'));
        }

        return response()->json(['data' => $query->get()->map(fn (Referral $r) => $this->meta($r, withPatient: false))]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $referral = $this->party($request, $id);
        $this->audit->record('referral.viewed', ['entity_type' => 'referral', 'entity_id' => $referral->id, 'facility_id' => $this->facilityOf($referral)]);

        return response()->json(['data' => $this->meta($referral, withPatient: true) + ['reason' => $referral->reason, 'outcome' => $referral->outcome, 'status_reason' => $referral->status_reason]]);
    }

    public function letter(Request $request, string $id): JsonResponse
    {
        $referral = $this->party($request, $id);
        $this->audit->record('referral.letter_viewed', ['entity_type' => 'referral', 'entity_id' => $referral->id, 'facility_id' => $this->facilityOf($referral)]);

        return response()->json(['data' => $this->documents->referralLetter($referral)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $referral = $this->party($request, $id, write: true);
        $data = $request->validate([
            'status' => ['required', Rule::in(['accepted', 'declined', 'completed', 'cancelled'])],
            'reason' => ['nullable', 'string', 'max:500'],
            'outcome' => ['nullable', 'string', 'max:4000'],
        ]);

        return response()->json(['data' => $this->referrals->transition($referral, $data['status'], $request->user(), $data['reason'] ?? null, $data['outcome'] ?? null)]);
    }

    /** The referral, if this user is on the sending or receiving side of it; otherwise 404 (its existence is not revealed). */
    private function party(Request $request, string $id, bool $write = false): Referral
    {
        abort_unless(Gate::any(['referrals.manage', 'clinical-notes.view']), 403);
        abort_if($write && ! Gate::allows('referrals.manage'), 403);
        $referral = Referral::query()->findOrFail($id);
        $sides = $this->referrals->sides($referral, $request->user());
        abort_unless($sides['sender'] || ($sides['receiver'] && Gate::allows('referrals.manage')), 404);

        return $referral;
    }

    private function facilityOf(Referral $r): ?string
    {
        return Encounter::query()->whereKey($r->encounter_id)->value('facility_id');
    }

    private function meta(Referral $r, bool $withPatient): array
    {
        $row = ['id' => $r->id, 'referral_number' => $r->referral_number, 'encounter_id' => $r->encounter_id, 'patient_id' => $r->patient_id,
            'from_facility_id' => $this->facilityOf($r), 'to_facility_id' => $r->to_facility_id, 'to_name' => $r->to_name, 'specialty' => $r->specialty,
            'urgency' => $r->urgency, 'status' => $r->status, 'created_at' => $r->created_at, 'responded_at' => $r->responded_at, 'closed_at' => $r->closed_at];
        if ($withPatient && ($p = Patient::query()->find($r->patient_id))) {
            $row['patient'] = ['mrn' => $p->mrn, 'name' => trim($p->first_name.' '.$p->last_name)];
        }

        return $row;
    }
}
