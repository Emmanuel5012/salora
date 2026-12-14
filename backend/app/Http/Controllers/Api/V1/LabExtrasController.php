<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Communication\Services\Notifier;
use App\Modules\Laboratory\Exceptions\LabException;
use App\Modules\Laboratory\Models\LabInstrument;
use App\Modules\Laboratory\Models\LabInstrumentResult;
use App\Modules\Laboratory\Models\LabOutsourced;
use App\Modules\Laboratory\Models\LabRequest;
use App\Modules\Laboratory\Models\LabRequestItem;
use App\Modules\Laboratory\Models\LabSample;
use App\Modules\Laboratory\Models\LabTest;
use App\Modules\Laboratory\Models\LabTestParameter;
use App\Modules\Laboratory\Models\MicroIsolate;
use App\Modules\Laboratory\Models\MicroReport;
use App\Modules\Laboratory\Models\MicroSusceptibility;
use App\Modules\Laboratory\Services\LabWorkflow;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Laboratory additions: culture and sensitivity reports, tests sent to an outside laboratory, and results arriving from an analyser.
 *
 * Analyser results are only STAGED here. A scientist accepts them, and acceptance goes through the same entry path as manual entry (received sample, passing QC,
 * reference ranges, delta check, second-person verification), so an instrument can never put a verified result into a patient's record on its own.
 * No analyser is connected: the endpoint takes plain JSON from whatever middleware translates the instrument's own protocol.
 */
class LabExtrasController extends Controller
{
    public function __construct(private readonly TenantContext $tenant, private readonly LabWorkflow $lab, private readonly AuditLogger $audit) {}

    // ------------------------------------------------------------ microbiology

    public function enterMicrobiology(Request $request, string $itemId): JsonResponse
    {
        Gate::authorize('lab-results.enter');
        $item = $this->item($itemId);
        $data = $request->validate([
            'growth' => ['required', Rule::in(['no_growth', 'growth', 'contaminated'])], 'gram_stain' => ['nullable', 'string', 'max:1000'], 'comment' => ['nullable', 'string', 'max:2000'],
            'correction_reason' => ['nullable', 'string', 'min:5', 'max:500'],
            'organisms' => ['sometimes', 'array', 'max:6'], 'organisms.*.name' => ['required', 'string', 'max:150'], 'organisms.*.colony_count' => ['nullable', 'string', 'max:40'],
            'organisms.*.susceptibilities' => ['sometimes', 'array', 'max:40'], 'organisms.*.susceptibilities.*.antibiotic' => ['required', 'string', 'max:100'],
            'organisms.*.susceptibilities.*.interpretation' => ['required', Rule::in(['S', 'I', 'R'])], 'organisms.*.susceptibilities.*.mic' => ['nullable', 'string', 'max:20'],
            'organisms.*.susceptibilities.*.zone_mm' => ['nullable', 'integer', 'between:0,60'],
        ]);
        $organisms = $data['organisms'] ?? [];
        if ($data['growth'] === 'growth' && $organisms === []) {
            return $this->error('organism_required', 'Name the organism(s) that grew.', 422);
        }
        if ($data['growth'] !== 'growth' && $organisms !== []) {
            return $this->error('no_organisms_expected', 'Organisms are recorded only when there was growth.', 422);
        }
        foreach ($organisms as $o) {
            $names = array_map(fn ($s) => mb_strtolower(trim($s['antibiotic'])), $o['susceptibilities'] ?? []);
            if (count($names) !== count(array_unique($names))) {
                return $this->error('duplicate_antibiotic', "An antibiotic is listed twice for {$o['name']}.", 422);
            }
        }

        $report = DB::transaction(function () use ($item, $data, $organisms, $request) {
            $item = LabRequestItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $labRequest = LabRequest::query()->findOrFail($item->request_id);
            $test = LabTest::query()->findOrFail($item->test_id);
            if ($test->kind !== 'microbiology') {
                throw new LabException('not_microbiology', 'This is not a culture and sensitivity test.', 422);
            }
            if (in_array($item->status, ['cancelled'], true) || $labRequest->status === 'cancelled') {
                throw new LabException('invalid_transition', 'This test was cancelled.', 409);
            }
            $sample = LabSample::query()->where('request_id', $labRequest->id)->where('specimen_type', $test->specimen_type)->whereIn('status', ['received', 'processing'])->first();
            if (! $sample) {
                throw new LabException('sample_not_received', 'There is no received, accepted sample for this test.', 409);
            }
            $previous = MicroReport::query()->where('request_item_id', $item->id)->orderByDesc('version')->first();
            if ($previous && in_array($item->status, ['resulted', 'verified'], true) && empty($data['correction_reason'])) {
                throw new LabException('correction_reason_required', 'A report already exists. Give the reason for the correction.', 422);
            }
            $report = MicroReport::query()->create(['request_item_id' => $item->id, 'version' => ($previous?->version ?? 0) + 1, 'growth' => $data['growth'], 'gram_stain' => $data['gram_stain'] ?? null,
                'comment' => $data['comment'] ?? null, 'entered_by' => $request->user()->id, 'entered_at' => now(), 'supersedes_id' => $previous?->id, 'correction_reason' => $previous ? ($data['correction_reason'] ?? 'Re-entered after verification was rejected') : null]);
            foreach (array_values($organisms) as $i => $o) {
                $isolate = MicroIsolate::query()->create(['report_id' => $report->id, 'organism' => trim($o['name']), 'colony_count' => $o['colony_count'] ?? null, 'position' => $i]);
                foreach ($o['susceptibilities'] ?? [] as $s) {
                    MicroSusceptibility::query()->create(['isolate_id' => $isolate->id, 'antibiotic' => trim($s['antibiotic']), 'interpretation' => $s['interpretation'], 'mic' => $s['mic'] ?? null, 'zone_mm' => $s['zone_mm'] ?? null]);
                }
            }
            $item->forceFill(['status' => 'resulted'])->save();
            if ($sample->status === 'received') {
                $sample->forceFill(['status' => 'processing'])->save();
            }
            if (in_array($labRequest->status, ['collected', 'ordered', 'completed'], true)) {
                $labRequest->forceFill(['status' => 'in_progress'])->save();
            }
            // A positive blood or CSF culture is something the clinician should hear about now. (The value stays hidden until verified.)
            if ($data['growth'] === 'growth' && in_array($test->specimen_type, ['blood', 'csf'], true) && $labRequest->ordered_by) {
                Notifier::safely(fn () => app(Notifier::class)->toUser((int) $labRequest->ordered_by, 'critical_result', 'A culture from a sterile site shows growth',
                    'Open the lab request. The report is shown once the laboratory has verified it.', 'lab_request', $labRequest->id, $labRequest->facility_id));
            }
            $this->audit->record('microbiology.entered', ['entity_type' => 'lab_request_item', 'entity_id' => $item->id, 'facility_id' => $labRequest->facility_id, 'justification' => $data['correction_reason'] ?? null,
                'changes' => ['version' => $report->version, 'growth' => $data['growth']]]);

            return $report;
        });

        return response()->json(['data' => $this->microReport($report)], 201);
    }

    public function showMicrobiology(Request $request, string $itemId): JsonResponse
    {
        Gate::authorize('lab-results.view');
        $item = $this->item($itemId);
        $staff = $request->user()->can('lab-results.enter') || $request->user()->can('lab-results.verify');
        abort_unless($staff || $item->status === 'verified', 404);
        $report = MicroReport::query()->where('request_item_id', $item->id)->orderByDesc('version')->first();
        abort_if($report === null, 404);
        $this->audit->record('microbiology.viewed', ['entity_type' => 'lab_request_item', 'entity_id' => $item->id]);

        return response()->json(['data' => $this->microReport($report) + ['history' => MicroReport::query()->where('request_item_id', $item->id)->orderBy('version')->get(['version', 'growth', 'entered_by', 'entered_at', 'correction_reason'])]]);
    }

    // ------------------------------------------------------------ outsourced tests

    public function outsource(Request $request, string $itemId): JsonResponse
    {
        Gate::authorize('lab-samples.manage');
        $item = $this->item($itemId);
        $data = $request->validate(['lab_name' => ['required', 'string', 'max:255'], 'tracking_ref' => ['nullable', 'string', 'max:100'], 'expected_back_on' => ['nullable', 'date', 'after_or_equal:today'], 'note' => ['nullable', 'string', 'max:300']]);
        $labRequest = LabRequest::query()->findOrFail($item->request_id);
        if ($item->status !== 'pending' || $labRequest->status === 'cancelled') {
            return $this->error('cannot_outsource', 'Only a test still waiting for a result can be sent out.', 409);
        }
        try {
            $o = LabOutsourced::query()->create($data + ['request_item_id' => $item->id, 'facility_id' => $labRequest->facility_id, 'sent_at' => now(), 'sent_by' => $request->user()->id, 'status' => 'sent', 'open_key' => $item->id]);
        } catch (UniqueConstraintViolationException) {
            return $this->error('already_outsourced', 'This test is already out at another laboratory.', 409);
        }
        $this->audit->record('lab.outsourced', ['entity_type' => 'lab_request_item', 'entity_id' => $item->id, 'facility_id' => $labRequest->facility_id, 'changes' => ['lab' => $data['lab_name']]]);

        return response()->json(['data' => $this->outsourced($o)], 201);
    }

    /** The outside laboratory's report is back. The scientist then enters its values like any other result. */
    public function outsourcedReceived(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-samples.manage');

        return response()->json(['data' => $this->outsourced($this->closeOutsourced($id, 'received', $request))]);
    }

    public function outsourcedCancel(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-samples.manage');

        return response()->json(['data' => $this->outsourced($this->closeOutsourced($id, 'cancelled', $request))]);
    }

    public function outsourcedList(Request $request): JsonResponse
    {
        Gate::authorize('lab-samples.manage');
        $f = $request->validate(['status' => ['nullable', Rule::in(['sent', 'received', 'cancelled'])], 'overdue' => ['nullable', 'boolean']]);
        $q = LabOutsourced::query()->orderBy('expected_back_on')->orderByDesc('sent_at');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $q->whereIn('facility_id', $ids);
        }
        isset($f['status']) && $q->where('status', $f['status']);
        if ($request->boolean('overdue')) {
            $q->where('status', 'sent')->whereNotNull('expected_back_on')->where('expected_back_on', '<', now()->toDateString());
        }

        return response()->json(['data' => $q->limit(200)->get()->map(fn ($o) => $this->outsourced($o))]);
    }

    private function closeOutsourced(string $id, string $to, Request $request): LabOutsourced
    {
        $o = LabOutsourced::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($o->facility_id), 404);

        return DB::transaction(function () use ($o, $to, $request) {
            $o = LabOutsourced::query()->whereKey($o->id)->lockForUpdate()->firstOrFail();
            abort_if($o->status !== 'sent', 409, "This send-out is already {$o->status}.");
            $o->forceFill(['status' => $to, 'received_at' => $to === 'received' ? now() : null, 'received_by' => $to === 'received' ? $request->user()->id : null, 'open_key' => null])->save();

            return $o;
        });
    }

    // ------------------------------------------------------------ instruments

    public function instruments(): JsonResponse
    {
        abort_unless(Gate::any(['lab-tests.manage', 'lab-results.enter']), 403);
        $q = LabInstrument::query()->orderBy('name');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $q->whereIn('facility_id', $ids);
        }

        return response()->json(['data' => $q->get()]);
    }

    public function createInstrument(Request $request): JsonResponse
    {
        Gate::authorize('lab-tests.manage');
        $data = $request->validate(['facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())], 'code' => ['required', 'string', 'max:40', 'alpha_dash'], 'name' => ['required', 'string', 'max:255']]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);
        abort_if(LabInstrument::query()->where('code', $data['code'])->exists(), 422, 'That instrument code already exists.');

        return response()->json(['data' => LabInstrument::query()->create($data)->refresh()], 201);
    }

    public function updateInstrument(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-tests.manage');
        $i = $this->instrument($id);
        $i->update($request->validate(['is_active' => ['required', 'boolean']]));

        return response()->json(['data' => $i->refresh()]);
    }

    /** Stage results the instrument reported. Each is matched to a sample by accession number and a test parameter by code; ones that match nothing are kept as unmatched. */
    public function receiveInstrumentResults(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-results.enter');
        $instrument = $this->instrument($id);
        abort_unless($instrument->is_active, 409, 'This instrument is switched off.');
        $data = $request->validate(['results' => ['required', 'array', 'min:1', 'max:500'], 'results.*.accession_number' => ['required', 'string', 'max:30'], 'results.*.parameter_code' => ['required', 'string', 'max:30'],
            'results.*.value' => ['required'], 'results.*.unit' => ['nullable', 'string', 'max:30'], 'results.*.measured_at' => ['nullable', 'date']]);
        $counts = ['staged' => 0, 'unmatched' => 0, 'duplicates' => 0];
        foreach ($data['results'] as $r) {
            [$itemId, $paramId] = $this->match($instrument, $r['accession_number'], $r['parameter_code']);
            try {
                LabInstrumentResult::query()->create(['instrument_id' => $instrument->id, 'accession_number' => $r['accession_number'], 'parameter_code' => $r['parameter_code'], 'value' => trim((string) $r['value']),
                    'unit' => $r['unit'] ?? null, 'measured_at' => isset($r['measured_at']) ? Carbon::parse($r['measured_at']) : now(), 'status' => $itemId ? 'pending' : 'unmatched',
                    'request_item_id' => $itemId, 'parameter_id' => $paramId, 'received_by' => $request->user()->id]);
                $itemId ? $counts['staged']++ : $counts['unmatched']++;
            } catch (UniqueConstraintViolationException) {
                $counts['duplicates']++;   // the same measurement re-sent by the middleware
            }
        }

        return response()->json(['data' => $counts], 201);
    }

    public function instrumentResults(Request $request): JsonResponse
    {
        Gate::authorize('lab-results.enter');
        $status = $request->validate(['status' => ['nullable', Rule::in(['pending', 'accepted', 'rejected', 'unmatched'])]])['status'] ?? 'pending';
        $q = LabInstrumentResult::query()->where('status', $status)->orderBy('created_at')->limit(300);
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $q->whereIn('instrument_id', LabInstrument::query()->whereIn('facility_id', $ids)->select('id'));
        }

        return response()->json(['data' => $q->get()->map(fn ($r) => $r->only(['id', 'instrument_id', 'accession_number', 'parameter_code', 'value', 'unit', 'measured_at', 'status', 'request_item_id', 'reject_reason']))]);
    }

    /**
     * Accept staged results into the patient's record. For each test, every one of its parameters must be among the accepted results (a partial set is
     * left pending and reported); entry then goes through the normal path, so a missing sample or failed QC stops it and is reported per test.
     */
    public function acceptInstrumentResults(Request $request): JsonResponse
    {
        Gate::authorize('lab-results.enter');
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['string', 'size:26']])['ids'];
        $rows = LabInstrumentResult::query()->whereIn('id', $ids)->where('status', 'pending')->get();
        $out = ['entered' => [], 'problems' => []];
        foreach ($rows->groupBy('request_item_id') as $itemId => $group) {
            $item = LabRequestItem::query()->find($itemId);
            if (! $item || ! $this->tenant->membership()->canAccessFacility(LabRequest::query()->whereKey($item->request_id)->value('facility_id'))) {
                continue;
            }
            $params = LabTestParameter::query()->where('test_id', $item->test_id)->get();
            $byParam = $group->sortByDesc('measured_at')->unique('parameter_id');
            $missing = $params->pluck('id')->diff($byParam->pluck('parameter_id'));
            if ($missing->isNotEmpty()) {
                $out['problems'][] = ['request_item_id' => $itemId, 'code' => 'incomplete_results', 'message' => 'Not every parameter of the test is in this set.', 'missing' => $params->whereIn('id', $missing)->pluck('code')->values()->all()];

                continue;
            }
            try {
                $this->lab->enterResults($item, $byParam->map(fn ($r) => ['parameter_id' => $r->parameter_id, 'value' => $r->value])->values()->all(), $request->user());
                LabInstrumentResult::query()->whereIn('id', $group->pluck('id'))->update(['status' => 'accepted', 'decided_by' => $request->user()->id, 'decided_at' => now()]);
                $out['entered'][] = $itemId;
            } catch (LabException $e) {
                $out['problems'][] = ['request_item_id' => $itemId, 'code' => $e->errorCode, 'message' => $e->getMessage()];
            }
        }

        return response()->json(['data' => $out]);
    }

    public function rejectInstrumentResult(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-results.enter');
        $r = LabInstrumentResult::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($this->instrument($r->instrument_id)->facility_id), 404);
        abort_unless(in_array($r->status, ['pending', 'unmatched'], true), 409, 'Already decided.');
        $r->forceFill(['status' => 'rejected', 'reject_reason' => $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']])['reason'], 'decided_by' => $request->user()->id, 'decided_at' => now()])->save();

        return response()->json(['data' => $r->only(['id', 'status', 'reject_reason'])]);
    }

    // ------------------------------------------------------------ helpers

    /** @return array{0: ?string, 1: ?string} the request item and parameter an instrument value belongs to */
    private function match(LabInstrument $instrument, string $accession, string $code): array
    {
        $sample = LabSample::query()->where('accession_number', $accession)->whereIn('status', ['received', 'processing'])->first();
        if (! $sample) {
            return [null, null];
        }
        $request = LabRequest::query()->where('facility_id', $instrument->facility_id)->find($sample->request_id);
        if (! $request) {
            return [null, null];
        }
        foreach (LabRequestItem::query()->where('request_id', $request->id)->where('status', 'pending')->get() as $item) {
            $test = LabTest::query()->find($item->test_id);
            if ($test && $test->specimen_type === $sample->specimen_type && $test->kind === 'standard' && ($p = LabTestParameter::query()->where('test_id', $test->id)->where('code', $code)->first())) {
                return [$item->id, $p->id];
            }
        }

        return [null, null];
    }

    private function item(string $id): LabRequestItem
    {
        $item = LabRequestItem::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility(LabRequest::query()->whereKey($item->request_id)->value('facility_id')), 404);

        return $item;
    }

    private function instrument(string $id): LabInstrument
    {
        $i = LabInstrument::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($i->facility_id), 404);

        return $i;
    }

    private function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }

    private function microReport(MicroReport $r): array
    {
        $clinical = Gate::allows('lab-results.enter') || Gate::allows('lab-results.verify') || Gate::allows('lab-results.view');
        $isolates = MicroIsolate::query()->where('report_id', $r->id)->orderBy('position')->get();
        $susc = MicroSusceptibility::query()->whereIn('isolate_id', $isolates->pluck('id'))->get()->groupBy('isolate_id');

        return ['request_item_id' => $r->request_item_id, 'version' => $r->version, 'growth' => $r->growth, 'gram_stain' => $clinical ? $r->gram_stain : null, 'comment' => $clinical ? $r->comment : null,
            'entered_by' => $r->entered_by, 'entered_at' => $r->entered_at, 'correction_reason' => $r->correction_reason,
            'isolates' => $isolates->map(fn ($i) => ['organism' => $i->organism, 'colony_count' => $i->colony_count,
                'susceptibilities' => ($susc[$i->id] ?? collect())->map(fn ($s) => ['antibiotic' => $s->antibiotic, 'interpretation' => $s->interpretation, 'mic' => $s->mic, 'zone_mm' => $s->zone_mm])->values()])->values()];
    }

    private function outsourced(LabOutsourced $o): array
    {
        return ['id' => $o->id, 'request_item_id' => $o->request_item_id, 'lab_name' => $o->lab_name, 'tracking_ref' => $o->tracking_ref, 'sent_at' => $o->sent_at, 'expected_back_on' => $o->expected_back_on?->toDateString(),
            'status' => $o->status, 'overdue' => $o->status === 'sent' && $o->expected_back_on !== null && $o->expected_back_on->lt(now()->startOfDay()), 'received_at' => $o->received_at, 'note' => $o->note];
    }
}
