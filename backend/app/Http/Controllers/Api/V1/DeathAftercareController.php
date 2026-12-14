<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\DeathCertificate;
use App\Modules\Clinical\Models\DeathRecord;
use App\Modules\Clinical\Models\MortuaryCase;
use App\Modules\Clinical\Models\MortuaryEvent;
use App\Modules\Clinical\Services\DeathAftercareService;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** The medical certificate of cause of death, the mortuary and the family notice that follow a recorded death. */
class DeathAftercareController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly DeathAftercareService $aftercare, private readonly AuditLogger $audit) {}

    // ---- certificate (doctors)

    public function issueCertificate(Request $request, string $deathId): JsonResponse
    {
        Gate::authorize('clinical-notes.sign');
        $death = $this->death($deathId);
        $data = $request->validate(['immediate_cause' => ['required', 'string', 'min:3', 'max:1000'], 'antecedent_cause' => ['nullable', 'string', 'max:1000'], 'underlying_cause' => ['nullable', 'string', 'max:1000'],
            'underlying_code' => ['nullable', 'string', 'max:20'], 'contributing_conditions' => ['nullable', 'string', 'max:1000'], 'manner' => ['required', Rule::in(DeathAftercareService::MANNERS)]]);

        return response()->json(['data' => $this->certificate($this->aftercare->issueCertificate($death, $data, $request->user()))], 201);
    }

    public function voidCertificate(Request $request, string $id): JsonResponse
    {
        Gate::authorize('clinical-notes.sign');
        $cert = $this->cert($id);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']])['reason'];

        return response()->json(['data' => $this->certificate($this->aftercare->voidCertificate($cert, $reason, $request->user()))]);
    }

    public function certificateDocument(string $id): JsonResponse
    {
        abort_unless(Gate::any(['clinical-notes.view', 'mortuary.manage']), 403);
        $cert = $this->cert($id);
        $this->audit->record('death_certificate.viewed', ['entity_type' => 'death_certificate', 'entity_id' => $cert->id]);

        return response()->json(['data' => $this->aftercare->certificateDocument($cert)]);
    }

    public function certificatesForDeath(string $deathId): JsonResponse
    {
        abort_unless(Gate::any(['clinical-notes.view', 'mortuary.manage']), 403);
        $death = $this->death($deathId);

        return response()->json(['data' => DeathCertificate::query()->where('death_record_id', $death->id)->orderBy('certified_at')->get()->map(fn ($c) => $this->certificate($c))]);
    }

    // ---- family

    public function notifyNextOfKin(Request $request, string $deathId): JsonResponse
    {
        abort_unless(Gate::any(['clinical-notes.sign', 'mortuary.manage']), 403);
        $death = $this->death($deathId);
        abort_if($death->reversed_at !== null, 409, 'This death record was reversed.');

        return response()->json(['data' => $this->aftercare->notifyNextOfKin($death, $request->user())]);
    }

    // ---- mortuary

    public function receive(Request $request, string $deathId): JsonResponse
    {
        Gate::authorize('mortuary.manage');
        $death = $this->death($deathId);
        $data = $request->validate(['location' => ['nullable', 'string', 'max:100'], 'belongings' => ['nullable', 'string', 'max:2000']]);

        return response()->json(['data' => $this->mortuary($this->aftercare->receive($death, $data['location'] ?? null, $data['belongings'] ?? null, $request->user()))], 201);
    }

    public function cases(Request $request): JsonResponse
    {
        Gate::authorize('mortuary.manage');
        $f = $request->validate(['status' => ['nullable', Rule::in(['received', 'released', 'cancelled'])], 'tag' => ['nullable', 'string', 'max:30']]);
        $q = MortuaryCase::query()->orderByDesc('received_at');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $q->whereIn('facility_id', $ids);
        }
        isset($f['status']) && $q->where('status', $f['status']);
        isset($f['tag']) && $q->where('tag_number', $f['tag']);
        $rows = $q->limit(100)->get();
        $people = Patient::query()->whereIn('id', $rows->pluck('patient_id'))->get()->keyBy('id');

        return response()->json(['data' => $rows->map(fn ($c) => $this->mortuary($c) + ['patient' => isset($people[$c->patient_id]) ? ['mrn' => $people[$c->patient_id]->mrn, 'name' => $people[$c->patient_id]->fullName()] : null])]);
    }

    public function showCase(string $id): JsonResponse
    {
        Gate::authorize('mortuary.manage');
        $case = $this->case($id);
        $this->audit->record('mortuary.viewed', ['entity_type' => 'mortuary_case', 'entity_id' => $case->id, 'facility_id' => $case->facility_id]);

        return response()->json(['data' => $this->mortuary($case) + ['belongings' => $case->belongings, 'released_to_id' => $case->released_to_id,
            'events' => MortuaryEvent::query()->where('case_id', $case->id)->orderBy('occurred_at')->orderBy('id')->get(['event', 'note', 'actor_user_id', 'occurred_at'])]]);
    }

    public function move(Request $request, string $id): JsonResponse
    {
        Gate::authorize('mortuary.manage');
        $loc = $request->validate(['location' => ['required', 'string', 'min:1', 'max:100']])['location'];

        return response()->json(['data' => $this->mortuary($this->aftercare->move($this->case($id), $loc, $request->user()))]);
    }

    public function hold(Request $request, string $id): JsonResponse
    {
        Gate::authorize('mortuary.manage');
        $d = $request->validate(['reason' => ['required', Rule::in(['coroner', 'police', 'other'])], 'note' => ['nullable', 'string', 'max:300']]);

        return response()->json(['data' => $this->mortuary($this->aftercare->hold($this->case($id), $d['reason'], $d['note'] ?? null, $request->user()))]);
    }

    public function liftHold(Request $request, string $id): JsonResponse
    {
        Gate::authorize('mortuary.manage');
        $ref = $request->validate(['reference' => ['required', 'string', 'min:3', 'max:100']])['reference'];

        return response()->json(['data' => $this->mortuary($this->aftercare->liftHold($this->case($id), $ref, $request->user()))]);
    }

    public function release(Request $request, string $id): JsonResponse
    {
        Gate::authorize('mortuary.manage');
        $d = $request->validate(['collector_name' => ['required', 'string', 'min:3', 'max:255'], 'relationship' => ['required', 'string', 'max:60'], 'id_type' => ['required', 'string', 'max:40'], 'id_reference' => ['required', 'string', 'min:3', 'max:100']]);

        return response()->json(['data' => $this->mortuary($this->aftercare->release($this->case($id), $d['collector_name'], $d['relationship'], $d['id_type'], $d['id_reference'], $request->user()))]);
    }

    // ---- helpers

    private function death(string $id): DeathRecord
    {
        $d = DeathRecord::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($d->facility_id), 404);

        return $d;
    }

    private function cert(string $id): DeathCertificate
    {
        $c = DeathCertificate::query()->findOrFail($id);
        $this->death($c->death_record_id);

        return $c;
    }

    private function case(string $id): MortuaryCase
    {
        $c = MortuaryCase::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($c->facility_id), 404);

        return $c;
    }

    private function certificate(DeathCertificate $c): array
    {
        return ['id' => $c->id, 'number' => $c->number, 'death_record_id' => $c->death_record_id, 'patient_id' => $c->patient_id, 'manner' => $c->manner, 'underlying_code' => $c->underlying_code,
            'coroner_referral_required' => $c->coroner_referral_required, 'certified_by' => $c->certified_by, 'certified_at' => $c->certified_at, 'status' => $c->voided_at ? 'void' : 'issued',
            'void_reason' => $c->void_reason];
    }

    private function mortuary(MortuaryCase $c): array
    {
        return ['id' => $c->id, 'death_record_id' => $c->death_record_id, 'patient_id' => $c->patient_id, 'facility_id' => $c->facility_id, 'tag_number' => $c->tag_number, 'status' => $c->status,
            'location' => $c->location, 'hold_reason' => $c->hold_reason, 'hold_note' => $c->hold_note, 'received_at' => $c->received_at, 'released_at' => $c->released_at,
            'released_to_name' => $c->released_to_name, 'released_to_relationship' => $c->released_to_relationship];
    }
}
