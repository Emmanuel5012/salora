<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Laboratory\Models\CriticalResultAlert;
use App\Modules\Laboratory\Models\LabQualityControl;
use App\Modules\Laboratory\Models\LabRequest;
use App\Modules\Laboratory\Models\LabRequestItem;
use App\Modules\Laboratory\Models\LabResult;
use App\Modules\Laboratory\Models\LabResultVerification;
use App\Modules\Laboratory\Models\LabSample;
use App\Modules\Laboratory\Models\LabSampleEvent;
use App\Modules\Laboratory\Models\LabTestParameter;
use App\Modules\Laboratory\Services\LabWorkflow;
use App\Modules\Patients\Models\Patient;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class LabRequestController extends Controller
{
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
            'patient_id' => ['nullable', 'string'], 'priority' => ['nullable', Rule::in(['routine', 'urgent', 'stat'])]]);
        $query = LabRequest::query()->orderByRaw("case priority when 'stat' then 0 when 'urgent' then 1 else 2 end")->orderBy('created_at');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }
        foreach (['status', 'patient_id', 'priority'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }
        $page = $query->cursorPaginate(50);
        $page->through(fn (LabRequest $r) => ['id' => $r->id, 'patient_id' => $r->patient_id, 'facility_id' => $r->facility_id, 'priority' => $r->priority,
            'status' => $r->status, 'encounter_id' => $r->encounter_id, 'created_at' => $r->created_at]);

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('lab-requests.create');
        $data = $request->validate([
            'patient_id' => ['required', 'string'], 'encounter_id' => ['nullable', 'string'],
            'facility_id' => ['required_without:encounter_id', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'external_requester' => ['required_without:encounter_id', 'nullable', 'string', 'max:255'],
            'priority' => ['sometimes', Rule::in(['routine', 'urgent', 'stat'])], 'clinical_notes' => ['nullable', 'string', 'max:2000'],
            'test_ids' => ['required', 'array', 'min:1', 'max:30'], 'test_ids.*' => ['string', 'distinct'],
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
        ], $data['test_ids'], $request->user());

        return response()->json(['data' => $this->present($labRequest, $request)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        Gate::authorize('lab-results.view');
        $labRequest = $this->find($id);
        $this->audit->record('lab_request.viewed', ['entity_type' => 'lab_request', 'entity_id' => $labRequest->id, 'facility_id' => $labRequest->facility_id]);

        return response()->json(['data' => $this->present($labRequest, $request)]);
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

        return response()->json(['data' => [
            'request_id' => $labRequest->id, 'patient_id' => $labRequest->patient_id, 'status' => $labRequest->status,
            'complete' => $labRequest->status === 'completed',
            'tests' => $items->map(fn ($item) => ['test' => $item->test_name, 'results' => $this->lab->currentResults($item)->map(fn ($r) => $this->resultRow($r))->all()])->all(),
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
        $data = $request->validate(['results' => ['required', 'array', 'min:1'], 'results.*.parameter_id' => ['required', 'string'], 'results.*.value' => ['required']]);
        $rows = $this->lab->enterResults($item, $data['results'], $request->user());

        return response()->json(['data' => $rows->map(fn ($r) => $this->resultRow($r))], 201);
    }

    public function correct(Request $request, string $resultId): JsonResponse
    {
        Gate::authorize('lab-results.enter');
        $result = LabResult::query()->findOrFail($resultId);
        $this->findItem($result->request_item_id);   // facility scope
        $data = $request->validate(['value' => ['required'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);

        return response()->json(['data' => $this->resultRow($this->lab->correct($result, (string) $data['value'], $data['reason'], $request->user()))], 201);
    }

    public function verify(Request $request, string $itemId): JsonResponse
    {
        Gate::authorize('lab-results.verify');
        $item = $this->findItem($itemId);
        $data = $request->validate(['outcome' => ['required', Rule::in(['approved', 'rejected'])], 'comment' => ['required_if:outcome,rejected', 'nullable', 'string', 'max:500']]);
        $item = $this->lab->verify($item, $data['outcome'], $data['comment'] ?? null, $request->user());

        return response()->json(['data' => ['id' => $item->id, 'status' => $item->status]]);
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

        // Clinicians learn that a critical result EXISTS, but not its value, until the lab has verified it.
        return response()->json(['data' => $query->get()->map(function (CriticalResultAlert $a) use ($isLabStaff) {
            $result = LabResult::query()->find($a->result_id);
            $item = $result ? LabRequestItem::query()->find($result->request_item_id) : null;
            $visible = $isLabStaff || ($item && $item->status === 'verified' && ! LabResult::query()->where('supersedes_id', $a->result_id)->exists());

            return $visible ? $a->toArray() : array_merge($a->only(['id', 'facility_id', 'patient_id', 'request_id', 'ordered_by', 'status', 'created_at']),
                ['result_id' => null, 'summary' => 'A critical result is awaiting laboratory verification.', 'pending_verification' => true]);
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

        return response()->json(['data' => $query->get()]);
    }

    // ---------------------------------------------------------------- internals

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
        $items = LabRequestItem::query()->where('request_id', $labRequest->id)->get();

        return $labRequest->only(['id', 'patient_id', 'facility_id', 'encounter_id', 'external_requester', 'priority', 'status', 'clinical_notes', 'cancel_reason', 'created_at'])
            + ['items' => $items->map(fn ($item) => ['id' => $item->id, 'test_id' => $item->test_id, 'test' => $item->test_name, 'status' => $item->status,
                'results' => ($isLabStaff || $item->status === 'verified') ? $this->lab->currentResults($item)->map(fn ($r) => $this->resultRow($r))->all() : []]),
                'samples' => LabSample::query()->where('request_id', $labRequest->id)->get()];
    }

    private function resultRow(LabResult $r): array
    {
        $p = LabTestParameter::query()->find($r->parameter_id);

        return ['id' => $r->id, 'parameter_id' => $r->parameter_id, 'parameter' => $p?->name, 'value' => $r->value, 'unit' => $r->unit, 'flag' => $r->flag,
            'reference' => $r->reference_text, 'entered_by' => $r->entered_by, 'entered_at' => $r->entered_at, 'supersedes_id' => $r->supersedes_id,
            'correction_reason' => $r->correction_reason];
    }
}
