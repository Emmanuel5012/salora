<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Models\Encounter;
use App\Modules\Clinical\Models\FluidEntry;
use App\Modules\Clinical\Models\NursingAssessment;
use App\Modules\Clinical\Services\AssessmentScorer;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Clinical\Services\EncounterService;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Fluid balance charting and nursing assessments (Braden, Morse, GCS, pain). Entries are never deleted: a wrong one is marked entered in error with a reason
 * and drops out of totals and trends. Writes need an open encounter at the caller's facility; reads follow the usual encounter access (with break-glass).
 */
class FluidAssessmentController extends Controller
{
    private const INTAKE = ['oral', 'iv', 'enteral', 'blood', 'other'];

    private const OUTPUT = ['urine', 'drain', 'vomit', 'stool', 'other'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ClinicalAccess $access,
        private readonly EncounterService $encounters,
        private readonly AssessmentScorer $scorer,
        private readonly AuditLogger $audit,
    ) {}

    // ------------------------------------------------------------ fluid balance

    public function addFluid(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'nursing.manage', true);
        $this->encounters->assertOpen($encounter);
        $data = $request->validate(['direction' => ['required', Rule::in(['intake', 'output'])], 'kind' => ['required', 'string', 'max:12'], 'volume_ml' => ['required', 'integer', 'between:1,5000'],
            'note' => ['nullable', 'string', 'max:200'], 'recorded_at' => ['nullable', 'date']]);
        if (! in_array($data['kind'], $data['direction'] === 'intake' ? self::INTAKE : self::OUTPUT, true)) {
            return $this->error('invalid_kind', 'That kind does not apply to '.$data['direction'].'.', 422);
        }
        $at = isset($data['recorded_at']) ? Carbon::parse($data['recorded_at']) : now();
        if ($at->gt(now()->addMinutes(5)) || $at->lt(now()->subHours(24))) {
            return $this->error('bad_time', 'A fluid entry can be back-dated by at most 24 hours and cannot be in the future.', 422);
        }
        $entry = FluidEntry::query()->create(['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'direction' => $data['direction'], 'kind' => $data['kind'],
            'volume_ml' => $data['volume_ml'], 'note' => $data['note'] ?? null, 'recorded_at' => $at, 'recorded_by' => $request->user()->id]);

        return response()->json(['data' => $this->fluid($entry)], 201);
    }

    /** The chart for one encounter over the last N hours (default 24): the entries, and intake, output and net. */
    public function encounterBalance(Request $request, string $encounterId): JsonResponse
    {
        [$encounter, $mode] = $this->access->encounter($request->user(), $encounterId, 'nursing.manage');
        $hours = $request->validate(['hours' => ['nullable', 'integer', 'between:1,168']])['hours'] ?? 24;
        $this->audit->record('fluid_balance.viewed', ['entity_type' => 'encounter', 'entity_id' => $encounter->id, 'facility_id' => $encounter->facility_id, 'changes' => ['access' => $mode]]);

        return response()->json(['data' => $this->balance(FluidEntry::query()->where('encounter_id', $encounter->id), (int) $hours)]);
    }

    public function patientBalance(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('nursing.manage');
        $patient = Patient::query()->findOrFail($patientId);
        $hours = $request->validate(['hours' => ['nullable', 'integer', 'between:1,168']])['hours'] ?? 24;
        $q = FluidEntry::query()->where('patient_id', $patient->id);
        $this->limitToFacilities($q);

        return response()->json(['data' => $this->balance($q, (int) $hours)]);
    }

    public function fluidInError(Request $request, string $id): JsonResponse
    {
        $entry = FluidEntry::query()->findOrFail($id);
        $this->access->encounter($request->user(), $entry->encounter_id, 'nursing.manage', true);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']])['reason'];
        abort_if($entry->entered_in_error, 409, 'Already marked as entered in error.');
        $entry->forceFill(['entered_in_error' => true, 'error_reason' => $reason])->save();

        return response()->json(['data' => $this->fluid($entry)]);
    }

    // ------------------------------------------------------------ assessments

    public function addAssessment(Request $request, string $encounterId): JsonResponse
    {
        [$encounter] = $this->access->encounter($request->user(), $encounterId, 'nursing.manage', true);
        $this->encounters->assertOpen($encounter);
        $data = $request->validate(['tool' => ['required', Rule::in(AssessmentScorer::TOOL_NAMES)], 'items' => ['required', 'array'], 'note' => ['nullable', 'string', 'max:1000']]);
        $scored = $this->scorer->score($data['tool'], $data['items']);
        $a = NursingAssessment::query()->create(['encounter_id' => $encounter->id, 'patient_id' => $encounter->patient_id, 'tool' => $data['tool'], 'items' => $scored['items'], 'score' => $scored['score'],
            'band' => $scored['band'], 'note' => $data['note'] ?? null, 'assessed_at' => now(), 'assessed_by' => $request->user()->id]);

        return response()->json(['data' => $this->assessment($a)], 201);
    }

    /** A patient's assessments, newest first (`tool` narrows to one scale for a trend). */
    public function patientAssessments(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('nursing.manage');
        $f = $request->validate(['tool' => ['nullable', Rule::in(AssessmentScorer::TOOL_NAMES)]]);
        $patient = Patient::query()->findOrFail($patientId);
        $q = NursingAssessment::query()->where('patient_id', $patient->id)->where('entered_in_error', false)->orderByDesc('assessed_at')->orderByDesc('id')->limit(100);
        isset($f['tool']) && $q->where('tool', $f['tool']);
        $this->limitToFacilities($q);
        $this->audit->record('nursing_assessments.viewed', ['entity_type' => 'patient', 'entity_id' => $patient->id]);

        return response()->json(['data' => $q->get()->map(fn ($a) => $this->assessment($a))]);
    }

    public function assessmentInError(Request $request, string $id): JsonResponse
    {
        $a = NursingAssessment::query()->findOrFail($id);
        $this->access->encounter($request->user(), $a->encounter_id, 'nursing.manage', true);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']])['reason'];
        abort_if($a->entered_in_error, 409, 'Already marked as entered in error.');
        $a->forceFill(['entered_in_error' => true, 'error_reason' => $reason])->save();

        return response()->json(['data' => $this->assessment($a)]);
    }

    // ------------------------------------------------------------ helpers

    private function limitToFacilities($query): void
    {
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('encounter_id', Encounter::query()->whereIn('facility_id', $ids)->select('id'));
        }
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function balance($query, int $hours): array
    {
        $since = now()->subHours($hours);
        $rows = (clone $query)->where('entered_in_error', false)->where('recorded_at', '>=', $since)->orderBy('recorded_at')->orderBy('id')->get();
        $in = (int) $rows->where('direction', 'intake')->sum('volume_ml');
        $out = (int) $rows->where('direction', 'output')->sum('volume_ml');

        return ['hours' => $hours, 'since' => $since->toIso8601String(), 'intake_ml' => $in, 'output_ml' => $out, 'net_ml' => $in - $out,
            'intake_by_kind' => $rows->where('direction', 'intake')->groupBy('kind')->map->sum('volume_ml'), 'output_by_kind' => $rows->where('direction', 'output')->groupBy('kind')->map->sum('volume_ml'),
            'entries' => $rows->map(fn ($e) => $this->fluid($e))->values()];
    }

    private function fluid(FluidEntry $e): array
    {
        return ['id' => $e->id, 'encounter_id' => $e->encounter_id, 'direction' => $e->direction, 'kind' => $e->kind, 'volume_ml' => $e->volume_ml, 'note' => $e->note,
            'recorded_at' => $e->recorded_at, 'recorded_by' => $e->recorded_by, 'entered_in_error' => $e->entered_in_error];
    }

    private function assessment(NursingAssessment $a): array
    {
        return ['id' => $a->id, 'encounter_id' => $a->encounter_id, 'patient_id' => $a->patient_id, 'tool' => $a->tool, 'items' => $a->items, 'score' => $a->score, 'band' => $a->band,
            'note' => Gate::allows('encounters.manage') ? $a->note : null, 'assessed_at' => $a->assessed_at, 'assessed_by' => $a->assessed_by, 'entered_in_error' => $a->entered_in_error];
    }
}
