<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Laboratory\Models\CriticalResultAlert;
use App\Modules\Laboratory\Models\LabQualityControl;
use App\Modules\Laboratory\Models\LabRequest;
use App\Modules\Laboratory\Models\LabRequestItem;
use App\Modules\Laboratory\Models\LabPanel;
use App\Modules\Laboratory\Models\LabResult;
use App\Modules\Laboratory\Models\LabResultVerification;
use App\Modules\Laboratory\Models\LabSample;
use App\Modules\Laboratory\Models\LabSampleEvent;
use App\Modules\Laboratory\Models\LabTest;
use App\Modules\Laboratory\Models\LabTestParameter;
use App\Modules\Laboratory\Services\LabReleaseService;
use App\Modules\Laboratory\Services\LabWorkflow;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class LabRequestController extends Controller
{
    use ScopesToFacilities;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ClinicalAccess $access,
        private readonly LabWorkflow $lab,
        private readonly AuditLogger $audit,
    ) {}

    // ---------------------------------------------------------------- requests

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('lab-results.view');
        $data = $request->validate(['status' => ['nullable', Rule::in(['ordered', 'collected', 'in_progress', 'completed', 'cancelled'])],
            'patient_id' => ['nullable', 'string'], 'encounter_id' => ['nullable', 'string'], 'priority' => ['nullable', Rule::in(['routine', 'urgent', 'stat'])], 'overdue' => ['nullable', 'boolean'],
            'needs' => ['nullable', Rule::in(['open', ...LabRequest::STEPS])], 'q' => ['nullable', 'string', 'max:40'], 'counts' => ['nullable', 'boolean']]);
        // The rank is a selected column, not a raw ORDER BY: a cursor leaves raw orders out of its condition, and the next page would then miss older routine requests.
        $query = LabRequest::query()->select('lab_requests.*')->selectRaw("(case priority when 'stat' then 0 when 'urgent' then 1 else 2 end) as urgency")
            ->orderBy('urgency')->orderBy('created_at')->orderBy('id');
        $this->limitFacilities($query);
        $mine = clone $query;
        foreach (['status', 'patient_id', 'encounter_id', 'priority'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }
        if (! empty($data['needs'])) {
            $query->needing($data['needs']);
        }
        if (! empty($data['q'])) {   // the number on the request or on a tube: typed, or read by a barcode scanner
            $q = addcslashes(trim($data['q']), '%_\\');
            $query->where(fn ($x) => $x->where('request_number', 'like', "{$q}%")->orWhereIn('id', LabSample::query()->where('accession_number', 'like', "{$q}%")->select('request_id')));
        }
        if ($request->boolean('overdue')) {
            $this->onlyLate($query);
        }
        $page = $query->cursorPaginate(50);
        $people = $this->who($page->pluck('patient_id'));
        $ids = $page->pluck('id');
        $tests = LabRequestItem::query()->whereIn('request_id', $ids)->where('status', '!=', 'cancelled')->orderBy('id')->get(['request_id', 'test_name'])->groupBy('request_id');
        $late = $this->onlyLate(LabRequest::query()->whereIn('id', $ids))->pluck('id')->flip();
        $needs = collect(LabRequest::STEPS)->mapWithKeys(fn ($step) => [$step => LabRequest::query()->whereIn('id', $ids)->needing($step)->pluck('id')->flip()]);
        $page->through(fn (LabRequest $r) => ['id' => $r->id, 'request_number' => $r->request_number, 'patient_id' => $r->patient_id, 'facility_id' => $r->facility_id, 'priority' => $r->priority,
            'urgency' => (int) $r->urgency, 'status' => $r->status, 'encounter_id' => $r->encounter_id, 'created_at' => $r->created_at, 'patient' => $people[$r->patient_id] ?? null,
            'tests' => ($tests[$r->id] ?? collect())->pluck('test_name')->all(), 'overdue' => $late->has($r->id), 'needs' => $needs->filter(fn ($has) => $has->has($r->id))->keys()->all()]);

        // How much is waiting at each step, for the whole list rather than this page.
        return response()->json($page->toArray() + ($request->boolean('counts') ? ['counts' => collect(['open', ...LabRequest::STEPS])->mapWithKeys(fn ($step) => [$step => (clone $mine)->needing($step)->count()])
            ->put('overdue', $this->onlyLate(clone $mine)->count())] : []));
    }

    /** At least one test still waits for a verified result past its due time. */
    private function onlyLate($query)
    {
        return $query->whereIn('id', LabRequestItem::query()->whereIn('status', ['pending', 'resulted'])->where('due_at', '<', now())->select('request_id'))
            ->whereIn('status', ['ordered', 'collected', 'in_progress']);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('lab-requests.create');
        $data = $request->validate([
            'patient_id' => ['required', 'string'], 'encounter_id' => ['nullable', 'string'],
            'facility_id' => ['required_without:encounter_id', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'external_requester' => ['required_without:encounter_id', 'nullable', 'string', 'max:255'],
            'priority' => ['sometimes', Rule::in(['routine', 'urgent', 'stat'])], 'clinical_notes' => ['nullable', 'string', 'max:2000'],
            'test_ids' => ['required_without:panel_ids', 'array', 'max:30'], 'test_ids.*' => ['string', 'distinct'],
            'panel_ids' => ['required_without:test_ids', 'array', 'max:10'], 'panel_ids.*' => ['string', 'distinct'],
            'duplicate_override_reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $patient = Patient::query()->findOrFail($data['patient_id']);
        abort_unless($patient->status === 'active', 422, 'The patient record is not active.');

        if (! empty($data['encounter_id'])) {
            [$encounter] = $this->access->encounter($request->user(), $data['encounter_id'], 'lab-requests.create', true);
            abort_unless($encounter->patient_id === $patient->id, 422, 'The encounter belongs to a different patient.');
            abort_unless($encounter->status === 'open', 409, 'The encounter is closed.');
            $facilityId = $encounter->facility_id;
        } else {
            $facilityId = $data['facility_id'];
            abort_unless($this->tenant->membership()->canAccessFacility($facilityId), 404);
        }

        $labRequest = $this->lab->createRequest([
            'facility_id' => $facilityId, 'patient_id' => $patient->id, 'encounter_id' => $data['encounter_id'] ?? null,
            'external_requester' => $data['external_requester'] ?? null, 'priority' => $data['priority'] ?? 'routine', 'clinical_notes' => $data['clinical_notes'] ?? null,
        ], $this->testIds($data), $request->user(), $data['duplicate_override_reason'] ?? null);

        return response()->json(['data' => $this->present($labRequest, $request)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-results.view');
        $labRequest = $this->find($id);
        $this->audit->record('lab_request.viewed', ['entity_type' => 'lab_request', 'entity_id' => $labRequest->id, 'facility_id' => $labRequest->facility_id]);

        return response()->json(['data' => $this->present($labRequest, $request)]);
    }

    /** Add tests (or whole panels) to a request that is still open. */
    public function addTests(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-requests.create');
        $labRequest = $this->find($id);
        $data = $request->validate([
            'test_ids' => ['required_without:panel_ids', 'array', 'max:30'], 'test_ids.*' => ['string', 'distinct'],
            'panel_ids' => ['required_without:test_ids', 'array', 'max:10'], 'panel_ids.*' => ['string', 'distinct'],
            'duplicate_override_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        return response()->json(['data' => $this->present($this->lab->addTests($labRequest, $this->testIds($data), $request->user(), $data['duplicate_override_reason'] ?? null), $request)], 201);
    }

    /** Cancel one test that has no results and is not billed. */
    public function cancelItem(Request $request, string $itemId): JsonResponse
    {
        abort_unless(Gate::any(['lab-requests.create', 'lab-samples.manage']), 403);
        $item = $this->findItem($itemId);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return response()->json(['data' => $this->present($this->lab->cancelItem($item, $reason), $request)]);
    }

    /**
     * A patient's verified results across requests, newest first (only the current value of each; corrections replace, they do not duplicate).
     * `parameter_id` gives one parameter's series for trending; `from` / `to` bound the entry date. Limited to the caller's facilities.
     */
    public function patientResults(Request $request, string $patientId): JsonResponse
    {
        Gate::authorize('lab-results.view');
        $data = $request->validate(['parameter_id' => ['nullable', 'string'], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $patient = Patient::query()->findOrFail($patientId);
        $requests = LabRequest::query()->where('patient_id', $patient->id);
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $requests->whereIn('facility_id', $ids);
        }
        $items = LabRequestItem::query()->where('status', 'verified')->whereIn('request_id', $requests->select('id'));
        $results = LabResult::query()->where('patient_id', $patient->id)->whereIn('request_item_id', $items->select('id'))
            ->whereNotIn('id', LabResult::query()->whereNotNull('supersedes_id')->select('supersedes_id'))
            ->when($data['parameter_id'] ?? null, fn ($q, $v) => $q->where('parameter_id', $v))
            ->when($data['from'] ?? null, fn ($q, $v) => $q->where('entered_at', '>=', $v))
            ->when($data['to'] ?? null, fn ($q, $v) => $q->where('entered_at', '<=', $v.' 23:59:59'))
            ->orderByDesc('entered_at')->orderByDesc('id')->limit(500)->get();
        $itemRows = LabRequestItem::query()->whereIn('id', $results->pluck('request_item_id')->unique())->get()->keyBy('id');
        $reqRows = LabRequest::query()->whereIn('id', $itemRows->pluck('request_id')->unique())->get()->keyBy('id');
        $this->audit->record('lab_results.patient_history_viewed', ['entity_type' => 'patient', 'entity_id' => $patient->id]);

        return response()->json(['data' => $results->map(function (LabResult $r) use ($itemRows, $reqRows) {
            $item = $itemRows[$r->request_item_id] ?? null;
            $req = $item ? ($reqRows[$item->request_id] ?? null) : null;

            return $this->resultRow($r) + ['test' => $item?->test_name, 'request_id' => $item?->request_id, 'request_number' => $req?->request_number, 'numeric_value' => $r->numeric_value];
        })->values()]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        abort_unless(Gate::any(['lab-requests.create', 'lab-samples.manage']), 403);
        $labRequest = $this->find($id);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return response()->json(['data' => $this->present($this->lab->cancel($labRequest, $reason), $request)]);
    }

    /** The verified-results report. Only verified tests appear. */
    public function report(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-results.view');
        $labRequest = $this->find($id);
        $items = LabRequestItem::query()->where('request_id', $labRequest->id)->where('status', 'verified')->get();
        $this->audit->record('lab_report.viewed', ['entity_type' => 'lab_request', 'entity_id' => $labRequest->id, 'facility_id' => $labRequest->facility_id]);

        $patient = Patient::query()->find($labRequest->patient_id);
        $facility = \App\Modules\Facilities\Models\Facility::query()->find($labRequest->facility_id);
        $names = fn ($userId) => $userId ? \App\Models\User::query()->whereKey($userId)->value('name') : null;
        $pending = LabRequestItem::query()->where('request_id', $labRequest->id)->whereNotIn('status', ['verified', 'cancelled'])->pluck('test_name')->all();

        return response()->json(['data' => [
            'request_id' => $labRequest->id, 'number' => $labRequest->request_number, 'patient_id' => $labRequest->patient_id, 'status' => $labRequest->status,
            'complete' => $labRequest->status === 'completed',
            'issued_at' => now()->toIso8601String(),
            'laboratory' => ['organization' => DB::table('organizations')->where('id', $labRequest->organization_id)->value('name'), 'facility' => $facility?->name],
            'patient' => ['mrn' => $patient?->mrn, 'name' => $patient ? trim($patient->first_name.' '.$patient->last_name) : null,
                'date_of_birth' => $patient?->date_of_birth?->toDateString(), 'sex' => $patient?->sex],
            'ordered_by' => $labRequest->external_requester ?? $names($labRequest->ordered_by),
            'samples' => LabSample::query()->where('request_id', $labRequest->id)->where('status', '!=', 'rejected')->get()
                ->map(fn ($x) => ['accession_number' => $x->accession_number, 'specimen' => $x->specimen_type, 'collected_at' => $x->collected_at?->toIso8601String()])->all(),
            'tests' => $items->map(function ($item) use ($names) {
                $v = LabResultVerification::query()->where('request_item_id', $item->id)->where('outcome', 'approved')->orderByDesc('verified_at')->orderByDesc('id')->first();

                return ['item_id' => $item->id, 'released_at' => app(LabReleaseService::class)->standing($item)?->released_at?->toIso8601String(), 'test' => $item->test_name, 'verified_by' => $v?->auto ? 'Automatic verification' : $names($v?->verified_by), 'verified_at' => $v?->verified_at?->toIso8601String(), 'auto_verified' => (bool) $v?->auto,
                    'results' => $this->lab->currentResults($item)->map(fn ($r) => $this->resultRow($r))->all(), 'microbiology' => $this->microFor($item)];
            })->all(),
            'pending_tests' => $pending,
        ]]);
    }

    // ---------------------------------------------------------------- samples

    public function collect(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-samples.collect');
        $samples = $this->lab->collectSamples($this->find($id), $request->user());

        return response()->json(['data' => $samples], 201);
    }

    public function receive(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-samples.manage');
        $sample = $this->findSample($id);

        return response()->json(['data' => $this->lab->receiveSample($sample, $request->user())]);
    }

    public function rejectSample(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-samples.manage');
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];

        return response()->json(['data' => $this->lab->rejectSample($this->findSample($id), $reason, $request->user())]);
    }

    public function sampleEvents(string $id): JsonResponse
    {
        Gate::authorize('lab-results.view');
        $sample = $this->findSample($id);

        return response()->json(['data' => LabSampleEvent::query()->where('sample_id', $sample->id)->orderBy('id')->get()]);
    }

    // ---------------------------------------------------------------- results

    public function enterResults(Request $request, string $itemId): JsonResponse
    {
        Gate::authorize('lab-results.enter');
        $item = $this->findItem($itemId);
        $data = $request->validate(['results' => ['required', 'array', 'min:1'], 'results.*.parameter_id' => ['required', 'string'], 'results.*.value' => ['required'], 'results.*.comment' => ['nullable', 'string', 'max:500']]);
        $rows = $this->lab->enterResults($item, $data['results'], $request->user());

        return response()->json(['data' => $rows->map(fn ($r) => $this->resultRow($r))], 201);
    }

    public function correct(Request $request, string $resultId): JsonResponse
    {
        Gate::authorize('lab-results.enter');
        $result = LabResult::query()->findOrFail($resultId);
        $this->findItem($result->request_item_id);   // facility scope
        $data = $request->validate(['value' => ['required'], 'reason' => ['required', 'string', 'min:5', 'max:500'], 'comment' => ['nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->resultRow($this->lab->correct($result, (string) $data['value'], $data['reason'], $request->user(), $data['comment'] ?? null))], 201);
    }

    public function verify(Request $request, string $itemId): JsonResponse
    {
        Gate::authorize('lab-results.verify');
        $item = $this->findItem($itemId);
        $data = $request->validate(['outcome' => ['required', Rule::in(['approved', 'rejected'])], 'comment' => ['required_if:outcome,rejected', 'nullable', 'string', 'max:500'], 'delta_reviewed' => ['sometimes', 'boolean']]);
        $item = $this->lab->verify($item, $data['outcome'], $data['comment'] ?? null, $request->user(), (bool) ($data['delta_reviewed'] ?? false));

        return response()->json(['data' => ['id' => $item->id, 'status' => $item->status]]);
    }

    /** The clinician's decision that the patient may read this test in their app. */
    public function release(Request $request, string $itemId): JsonResponse
    {
        Gate::authorize('lab-results.release');
        $item = $this->findItem($itemId);
        $data = $request->validate(['message' => ['nullable', 'string', 'max:500']]);
        $r = app(LabReleaseService::class)->release($item, $data['message'] ?? null, $request->user());

        return response()->json(['data' => ['id' => $item->id, 'released_at' => $r->released_at]]);
    }

    public function withdrawRelease(Request $request, string $itemId): JsonResponse
    {
        Gate::authorize('lab-results.release');
        $item = $this->findItem($itemId);
        app(LabReleaseService::class)->withdraw($item, $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason']);

        return response()->json(['data' => ['id' => $item->id, 'released_at' => null]]);
    }

    // ---------------------------------------------------------------- critical results and QC

    public function criticalResults(): JsonResponse
    {
        Gate::authorize('critical-results.acknowledge');
        $query = CriticalResultAlert::query()->where('status', 'open')->orderBy('created_at');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }

        $isLabStaff = request()->user()->can('lab-results.enter') || request()->user()->can('lab-results.verify');

        $alerts = $query->get();
        $people = $this->who($alerts->pluck('patient_id'));

        // Clinicians learn that a critical result EXISTS, but not its value, until the lab has verified it.
        return response()->json(['data' => $alerts->map(function (CriticalResultAlert $a) use ($isLabStaff, $people) {
            $result = LabResult::query()->find($a->result_id);
            $item = $result ? LabRequestItem::query()->find($result->request_item_id) : null;
            $visible = $isLabStaff || ($item && $item->status === 'verified' && ! LabResult::query()->where('supersedes_id', $a->result_id)->exists());

            return ($visible ? $a->toArray() : array_merge($a->only(['id', 'facility_id', 'patient_id', 'request_id', 'ordered_by', 'status', 'created_at']),
                ['result_id' => null, 'summary' => 'A critical result is awaiting laboratory verification.', 'pending_verification' => true])) + ['patient' => $people[$a->patient_id] ?? null];
        })->values()]);
    }

    public function acknowledge(Request $request, string $id): JsonResponse
    {
        Gate::authorize('critical-results.acknowledge');
        $alert = CriticalResultAlert::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($alert->facility_id), 404);
        abort_if($alert->status !== 'open', 409, 'Already acknowledged.');
        $note = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']])['note'];
        $alert->forceFill(['status' => 'acknowledged', 'acknowledged_by' => $request->user()->id, 'acknowledged_at' => now(), 'acknowledgement_note' => $note])->save();
        $this->audit->record('critical_result.acknowledged', ['entity_type' => 'critical_result_alert', 'entity_id' => $alert->id, 'facility_id' => $alert->facility_id, 'justification' => $note]);

        return response()->json(['data' => $alert]);
    }

    public function recordQc(Request $request): JsonResponse
    {
        Gate::authorize('lab-qc.manage');
        $data = $request->validate([
            'facility_id' => ['required', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'parameter_id' => ['required', Rule::exists('lab_test_parameters', 'id')->where('organization_id', $this->tenant->id())],
            'level' => ['required', Rule::in(['low', 'normal', 'high'])], 'lot_number' => ['nullable', 'string', 'max:60'],
            'measured_value' => ['required', 'numeric'], 'acceptable_low' => ['required', 'numeric'], 'acceptable_high' => ['required', 'numeric', 'gte:acceptable_low'],
        ]);
        abort_unless($this->tenant->membership()->canAccessFacility($data['facility_id']), 404);

        return response()->json(['data' => $this->lab->recordQc($data, $request->user())], 201);
    }

    public function qcRuns(Request $request): JsonResponse
    {
        Gate::authorize('lab-qc.manage');
        $query = LabQualityControl::query()->orderByDesc('performed_at')->limit(100);
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }
        if ($request->filled('parameter_id')) {
            $query->where('parameter_id', $request->string('parameter_id'));
        }

        $runs = $query->get();
        $parameters = LabTestParameter::query()->whereIn('id', $runs->pluck('parameter_id')->unique())->get(['id', 'name', 'unit', 'result_type'])->keyBy('id');
        $people = \App\Models\User::query()->whereIn('id', $runs->pluck('performed_by')->unique())->pluck('name', 'id');

        return response()->json(['data' => $runs->map(fn ($r) => $r->toArray() + ['parameter' => $parameters->get($r->parameter_id)?->name, 'unit' => $parameters->get($r->parameter_id)?->unit, 'result_type' => $parameters->get($r->parameter_id)?->result_type, 'performed_by_name' => $people[$r->performed_by] ?? null])]);
    }

    // ---------------------------------------------------------------- internals

    /** An alert or a work list must say WHO it is about, like every other list. Name and number only, and only for staff who may see patients. */
    private function who(iterable $ids): array
    {
        return Gate::allows('patients.view') ? $this->patientSummaries($ids) : [];
    }

    private function find(string $id): LabRequest
    {
        $labRequest = LabRequest::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($labRequest->facility_id), 404);

        return $labRequest;
    }

    private function findItem(string $id): LabRequestItem
    {
        $item = LabRequestItem::query()->findOrFail($id);
        $this->find($item->request_id);

        return $item;
    }

    private function findSample(string $id): LabSample
    {
        $sample = LabSample::query()->findOrFail($id);
        $this->find($sample->request_id);

        return $sample;
    }

    /** Staff who produce results see everything; everyone else only sees VERIFIED results. */
    private function present(LabRequest $labRequest, Request $request): array
    {
        $isLabStaff = $request->user()->can('lab-results.enter') || $request->user()->can('lab-results.verify');
        $mayEnter = $request->user()->can('lab-results.enter');
        $items = LabRequestItem::query()->where('request_id', $labRequest->id)->orderBy('id')->get();
        $tests = LabTest::query()->whereIn('id', $items->pluck('test_id'))->get()->keyBy('id');
        $names = \App\Models\User::query()->whereKey($labRequest->ordered_by)->pluck('name', 'id');
        $p = Gate::allows('patients.view') ? Patient::query()->find($labRequest->patient_id) : null;

        return $labRequest->only(['id', 'request_number', 'patient_id', 'facility_id', 'encounter_id', 'external_requester', 'priority', 'status', 'clinical_notes', 'cancel_reason', 'created_at'])
            // Whose tubes and values these are: nothing is labelled or typed without it.
            + ['patient' => $p ? ['id' => $p->id, 'mrn' => $p->mrn, 'name' => $p->fullName(), 'date_of_birth' => $p->date_of_birth?->toDateString(), 'sex' => $p->sex] : null,
                'ordered_by_name' => $labRequest->external_requester ?? $names->first(),
                'needs' => collect(LabRequest::STEPS)->filter(fn ($step) => LabRequest::query()->whereKey($labRequest->id)->needing($step)->exists())->values()->all()]
            + ['items' => $items->map(fn ($item) => ['id' => $item->id, 'test_id' => $item->test_id, 'test' => $item->test_name, 'status' => $item->status, 'cancel_reason' => $item->cancel_reason,
                'released_to_patient_at' => app(LabReleaseService::class)->standing($item)?->released_at,
                'due_at' => $item->due_at, 'overdue' => $item->due_at !== null && $item->due_at->isPast() && in_array($item->status, ['pending', 'resulted'], true),
                'results' => ($isLabStaff || $item->status === 'verified') ? $this->lab->currentResults($item)->map(fn ($r) => $this->resultRow($r))->all() : [],
                'microbiology' => ($isLabStaff || $item->status === 'verified') ? $this->microFor($item) : null]
                + $this->bench($item, $tests[$item->test_id] ?? null, $labRequest, $request, $isLabStaff, $mayEnter)),
                'samples' => LabSample::query()->where('request_id', $labRequest->id)->get()];
    }

    /** What someone at the bench needs for the next step of a test: the tube, the values to fill in, why it came back, and who may check it. */
    private function bench(LabRequestItem $item, ?LabTest $test, LabRequest $labRequest, Request $request, bool $isLabStaff, bool $mayEnter): array
    {
        $out = ['kind' => $test?->kind, 'specimen_type' => $test?->specimen_type, 'container' => $test?->container, 'collection_instructions' => $test?->collection_instructions];
        if (! $isLabStaff) {
            return $out;
        }
        $last = $item->status === 'pending' ? LabResultVerification::query()->where('request_item_id', $item->id)->orderByDesc('verified_at')->orderByDesc('id')->first() : null;
        $out += ['sent_back_because' => $last?->outcome === 'rejected' ? $last->comment : null, 'second_person_needed' => $item->status === 'resulted' && $this->lab->needsSecondPerson($item, $request->user())];
        if ($mayEnter && $test) {
            $out['parameters'] = LabTestParameter::query()->where('test_id', $test->id)->orderBy('sort_order')->orderBy('id')->get()->map(fn (LabTestParameter $p) => [
                'id' => $p->id, 'name' => $p->name, 'unit' => $p->unit, 'result_type' => $p->result_type, 'options' => $p->options,
                'qc_problem' => $this->lab->qcProblem($p, $labRequest->facility_id)?->getMessage()])->all();
        }

        return $out;
    }

    private function resultRow(LabResult $r): array
    {
        $p = LabTestParameter::query()->find($r->parameter_id);

        return ['id' => $r->id, 'parameter_id' => $r->parameter_id, 'parameter' => $p?->name, 'value' => $r->value, 'unit' => $r->unit, 'flag' => $r->flag,
            'reference' => $r->reference_text, 'entered_by' => $r->entered_by, 'entered_at' => $r->entered_at, 'supersedes_id' => $r->supersedes_id,
            'correction_reason' => $r->correction_reason, 'comment' => $r->comment,
            'delta_flag' => (bool) $r->delta_flag, 'delta_previous' => $r->delta_previous, 'delta_change_percent' => $r->delta_change_percent];
    }

    /** The current culture and sensitivity report of a test, or null for an ordinary test. */
    private function microFor(LabRequestItem $item): ?array
    {
        $r = \App\Modules\Laboratory\Models\MicroReport::query()->where('request_item_id', $item->id)->orderByDesc('version')->first();
        if (! $r) {
            return null;
        }
        $isolates = \App\Modules\Laboratory\Models\MicroIsolate::query()->where('report_id', $r->id)->orderBy('position')->get();
        $susc = \App\Modules\Laboratory\Models\MicroSusceptibility::query()->whereIn('isolate_id', $isolates->pluck('id'))->get()->groupBy('isolate_id');

        return ['version' => $r->version, 'growth' => $r->growth, 'gram_stain' => $r->gram_stain, 'comment' => $r->comment,
            'isolates' => $isolates->map(fn ($i) => ['organism' => $i->organism, 'colony_count' => $i->colony_count,
                'susceptibilities' => ($susc[$i->id] ?? collect())->map(fn ($s) => ['antibiotic' => $s->antibiotic, 'interpretation' => $s->interpretation, 'mic' => $s->mic, 'zone_mm' => $s->zone_mm])->values()])->values()];
    }

    /** @return array<int, string> test ids from the request's tests plus the tests of its panels (active panels only) */
    private function testIds(array $data): array
    {
        $ids = $data['test_ids'] ?? [];
        foreach ($data['panel_ids'] ?? [] as $panelId) {
            $panel = LabPanel::query()->where('is_active', true)->find($panelId) ?? abort(422, 'A panel does not exist or is inactive.');
            $ids = array_merge($ids, DB::table('lab_panel_tests')->where('organization_id', $panel->organization_id)->where('panel_id', $panel->id)->pluck('test_id')->all());
        }

        return array_values(array_unique($ids));
    }
}
