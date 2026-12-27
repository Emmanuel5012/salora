<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Models\Bed;
use App\Modules\Operations\Models\Ward;
use App\Modules\Operations\Models\WardRound;
use App\Modules\Operations\Models\WardRoundEntry;
use App\Modules\Operations\Services\WardCareService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Ward rounds: a clinician opens a round on a ward, records what they found and planned for each admitted patient they see, and closes it. The close
 * reports who on the ward was not seen. One open round per ward (unique index), one entry per patient per round. Notes and plans are clinical text:
 * only clinical staff (encounters.manage) read them.
 */
class WardRoundController extends Controller
{
    use ScopesToFacilities;

    public function __construct(private readonly TenantContext $tenant, private readonly AuditLogger $audit, private readonly WardCareService $care) {}

    public function start(Request $request, string $wardId): JsonResponse
    {
        Gate::authorize('encounters.manage');

        return response()->json(['data' => $this->present($this->care->startRound($this->ward($wardId), $request->user()))], 201);
    }

    public function index(string $wardId): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $ward = $this->ward($wardId);

        $rounds = WardRound::query()->where('ward_id', $ward->id)->orderByDesc('started_at')->limit(30)->get();
        $names = $this->staffNames($rounds->flatMap(fn ($r) => [$r->started_by, $r->ended_by]));
        $seen = WardRoundEntry::query()->whereIn('round_id', $rounds->whereNull('ended_at')->pluck('id'))->count();

        return response()->json(['data' => $rounds->map(fn ($r) => array_merge($this->summary($r, $names), $r->ended_at ? [] : ['patients_on_ward' => $this->care->onWard($ward->id)->count(), 'patients_seen' => $seen]))]);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $round = $this->round($id);
        $this->audit->record('ward_round.viewed', ['entity_type' => 'ward_round', 'entity_id' => $round->id, 'facility_id' => $round->facility_id]);

        return response()->json(['data' => $this->present($round)]);
    }

    public function addEntry(Request $request, string $id): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $round = $this->round($id);
        $data = $request->validate(['admission_id' => ['required', 'string', 'size:26'], 'note' => ['required', 'string', 'min:3', 'max:4000'], 'plan' => ['nullable', 'string', 'max:4000'], 'needs_review' => ['sometimes', 'boolean']]);

        return response()->json(['data' => $this->entries(collect([$this->care->seeOnRound($round, $data, $request->user())]))[0]], 201);
    }

    /** What was found and planned on the rounds of one stay, newest first. */
    public function forStay(string $id): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $stay = Admission::query()->findOrFail($id);
        $this->facilityOr404($stay->facility_id);
        $this->audit->record('ward_round.stay_viewed', ['entity_type' => 'admission', 'entity_id' => $stay->id, 'facility_id' => $stay->facility_id]);

        return response()->json(['data' => $this->entries(WardRoundEntry::query()->where('admission_id', $stay->id)->orderByDesc('seen_at')->orderByDesc('id')->limit(60)->get())]);
    }

    /** Close the round. The reply says who on the ward was not seen. */
    public function end(Request $request, string $id): JsonResponse
    {
        Gate::authorize('encounters.manage');
        $data = $request->validate(['summary' => ['nullable', 'string', 'max:4000']]);

        return response()->json(['data' => $this->present($this->care->endRound($this->round($id), $data['summary'] ?? null, $request->user()), reportNotSeen: true)]);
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

    private function summary(WardRound $r, Collection $names): array
    {
        return ['id' => $r->id, 'ward_id' => $r->ward_id, 'started_by_name' => $names[$r->started_by] ?? null, 'ended_by_name' => $names[$r->ended_by] ?? null, 'started_by' => $r->started_by, 'started_at' => $r->started_at, 'ended_by' => $r->ended_by, 'ended_at' => $r->ended_at,
            'status' => $r->ended_at ? 'ended' : 'open', 'patients_on_ward' => $r->patients_on_ward, 'patients_seen' => $r->patients_seen];
    }

    /**
     * What was found, with names: whose bed it was, who saw them, and what was planned.
     *
     * @param  Collection<int, WardRoundEntry>  $entries
     */
    private function entries(Collection $entries): Collection
    {
        $clinical = $this->canReadClinical();
        $people = $this->patientsInBed($entries->pluck('patient_id'));
        $names = $this->staffNames($entries->pluck('seen_by'));
        $beds = $this->beds(Admission::query()->whereIn('id', $entries->pluck('admission_id'))->get());

        return $entries->toBase()->map(fn ($e) => ['id' => $e->id, 'admission_id' => $e->admission_id, 'patient_id' => $e->patient_id, 'patient' => $people[$e->patient_id] ?? null, 'bed' => $beds[$e->admission_id] ?? null,
            'seen_by' => $e->seen_by, 'seen_by_name' => $names[$e->seen_by] ?? null, 'seen_at' => $e->seen_at, 'note' => $clinical ? $e->note : null, 'plan' => $clinical ? $e->plan : null, 'needs_review' => $e->needs_review])->values();
    }

    /** @return array<string, ?string> the bed each stay is in now, by admission id */
    private function beds(Collection $stays): array
    {
        $labels = Bed::query()->whereIn('id', $stays->pluck('bed_id'))->pluck('label', 'id');

        return $stays->mapWithKeys(fn ($a) => [$a->id => $labels[$a->bed_id] ?? null])->all();
    }

    private function present(WardRound $round, bool $reportNotSeen = false): array
    {
        $entries = WardRoundEntry::query()->where('round_id', $round->id)->orderBy('seen_at')->orderBy('id')->get();
        $clinical = $this->canReadClinical();
        $out = $this->summary($round, $this->staffNames([$round->started_by, $round->ended_by])) + ['ward_name' => Ward::query()->whereKey($round->ward_id)->value('name'), 'facility_id' => $round->facility_id,
            'summary_text' => $clinical ? $round->summary : null, 'entries' => $this->entries($entries), 'not_seen' => null];
        if ($round->ended_at && ! $reportNotSeen) {
            return $out;                                         // who was there and not seen is known only while the round goes on
        }
        $waiting = $this->care->onWard($round->ward_id)->reject(fn ($a) => $entries->contains('admission_id', $a->id));
        $people = $this->patientsInBed($waiting->pluck('patient_id'));
        $beds = $this->beds($waiting);
        // What was planned last time is what this round looks at first.
        $last = $this->entries(WardRoundEntry::query()->whereIn('admission_id', $waiting->pluck('id'))->orderBy('seen_at')->orderBy('id')->get()->keyBy('admission_id')->values())->keyBy('admission_id');

        return array_merge($out, ['not_seen' => $waiting->map(fn ($a) => ['admission_id' => $a->id, 'patient' => $people[$a->patient_id] ?? null, 'bed_id' => $a->bed_id, 'bed' => $beds[$a->id] ?? null, 'admitted_at' => $a->admitted_at,
            'last_entry' => isset($last[$a->id]) ? Arr::only($last[$a->id], ['seen_at', 'seen_by_name', 'note', 'plan', 'needs_review']) : null])->values()]);
    }
}
