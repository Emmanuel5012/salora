<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\Ward;
use App\Modules\Operations\Models\WardRound;
use App\Modules\Operations\Models\WardRoundEntry;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Ward rounds: a clinician opens a round on a ward, records what they found and planned for each admitted patient they see, and closes it. The close
 * reports who on the ward was not seen. One open round per ward (unique index), one entry per patient per round. Notes and plans are clinical text:
 * only clinical staff (encounters.manage) read them.
 */
class WardRoundController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit) {}

    public function start(Request $request, string $wardId): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $ward = $this->ward($wardId);
        abort_unless($ward->is_active, 422, 'This ward is closed.');
        try {
            $round = WardRound::query()->create(['facility_id' => $ward->facility_id, 'ward_id' => $ward->id, 'started_by' => $request->user()->id, 'started_at' => now(), 'open_key' => $ward->id]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['error' => ['code' => 'round_open', 'message' => 'A round is already open on this ward. Finish it first.']], 409);
        }
        $this->audit->record('ward_round.started', ['entity_type' => 'ward_round', 'entity_id' => $round->id, 'facility_id' => $ward->facility_id]);

        return response()->json(['data' => $this->present($round, $this->onWard($ward))], 201);
    }

    public function index(string $wardId): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $ward = $this->ward($wardId);

        return response()->json(['data' => WardRound::query()->where('ward_id', $ward->id)->orderByDesc('started_at')->limit(30)->get()->map(fn ($r) => $this->summary($r))]);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $round = $this->round($id);
        $ward = Ward::query()->findOrFail($round->ward_id);
        $this->audit->record('ward_round.viewed', ['entity_type' => 'ward_round', 'entity_id' => $round->id, 'facility_id' => $round->facility_id]);

        return response()->json(['data' => $this->present($round, $this->onWard($ward))]);
    }

    public function addEntry(Request $request, string $id): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $round = $this->round($id);
        abort_if($round->ended_at !== null, 409, 'This round has ended.');
        $data = $request->validate(['admission_id' => ['required', 'string', 'size:26'], 'note' => ['required', 'string', 'min:3', 'max:4000'], 'plan' => ['nullable', 'string', 'max:4000'], 'needs_review' => ['sometimes', 'boolean']]);
        $admission = Admission::query()->where('ward_id', $round->ward_id)->where('status', 'admitted')->find($data['admission_id']);
        if (! $admission) {
            return response()->json(['error' => ['code' => 'not_on_ward', 'message' => 'That patient is not currently admitted on this ward.']], 409);
        }
        try {
            $entry = WardRoundEntry::query()->create(['round_id' => $round->id, 'admission_id' => $admission->id, 'patient_id' => $admission->patient_id, 'seen_by' => $request->user()->id,
                'seen_at' => now(), 'note' => trim($data['note']), 'plan' => $data['plan'] ?? null, 'needs_review' => (bool) ($data['needs_review'] ?? false)]);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['error' => ['code' => 'already_seen', 'message' => 'This patient already has an entry in this round.']], 409);
        }

        return response()->json(['data' => $this->entry($entry)], 201);
    }

    /** Close the round. The reply says who on the ward was not seen. */
    public function end(Request $request, string $id): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $data = $request->validate(['summary' => ['nullable', 'string', 'max:4000']]);
        $round = DB::transaction(function () use ($id, $data, $request) {
            $round = WardRound::query()->whereKey($this->round($id)->id)->lockForUpdate()->firstOrFail();
            abort_if($round->ended_at !== null, 409, 'This round has already ended.');
            $ward = Ward::query()->findOrFail($round->ward_id);
            $round->forceFill(['ended_at' => now(), 'ended_by' => $request->user()->id, 'summary' => $data['summary'] ?? null, 'open_key' => null,
                'patients_on_ward' => $this->onWard($ward)->count(), 'patients_seen' => WardRoundEntry::query()->where('round_id', $round->id)->count()])->save();

            return $round;
        });
        $this->audit->record('ward_round.ended', ['entity_type' => 'ward_round', 'entity_id' => $round->id, 'facility_id' => $round->facility_id, 'changes' => ['seen' => $round->patients_seen, 'on_ward' => $round->patients_on_ward]]);

        return response()->json(['data' => $this->present($round, $this->onWard(Ward::query()->findOrFail($round->ward_id)), reportNotSeen: true)]);
    }

    private function ward(string $id): Ward
    {
        $ward = Ward::query()->findOrFail($id);
        $this->facilityOr404($ward->facility_id);

        return $ward;
    }

    private function round(string $id): WardRound
    {
        $round = WardRound::query()->findOrFail($id);
        $this->facilityOr404($round->facility_id);

        return $round;
    }

    private function onWard(Ward $ward)
    {
        return Admission::query()->where('ward_id', $ward->id)->where('status', 'admitted')->get();
    }

    private function summary(WardRound $r): array
    {
        return ['id' => $r->id, 'ward_id' => $r->ward_id, 'started_by' => $r->started_by, 'started_at' => $r->started_at, 'ended_by' => $r->ended_by, 'ended_at' => $r->ended_at,
            'status' => $r->ended_at ? 'ended' : 'open', 'patients_on_ward' => $r->patients_on_ward, 'patients_seen' => $r->patients_seen];
    }

    private function entry(WardRoundEntry $e): array
    {
        $clinical = $this->canReadClinical();

        return ['id' => $e->id, 'admission_id' => $e->admission_id, 'patient_id' => $e->patient_id, 'seen_by' => $e->seen_by, 'seen_at' => $e->seen_at,
            'note' => $clinical ? $e->note : null, 'plan' => $clinical ? $e->plan : null, 'needs_review' => $e->needs_review];
    }

    /** @param \Illuminate\Support\Collection<int, Admission> $onWard */
    private function present(WardRound $round, $onWard, bool $reportNotSeen = false): array
    {
        $entries = WardRoundEntry::query()->where('round_id', $round->id)->orderBy('seen_at')->get();
        $seen = $entries->pluck('admission_id')->all();
        $people = $this->patientSummaries($onWard->pluck('patient_id'));
        $clinical = $this->canReadClinical();

        return $this->summary($round) + ['summary_text' => $clinical ? $round->summary : null, 'entries' => $entries->map(fn ($e) => $this->entry($e))->values(),
            'not_seen' => ($round->ended_at && ! $reportNotSeen) ? null : $onWard->reject(fn ($a) => in_array($a->id, $seen, true))->map(fn ($a) => ['admission_id' => $a->id, 'patient' => $people[$a->patient_id] ?? null, 'bed_id' => $a->bed_id])->values()];
    }
}
