<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ScopesToFacilities;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Operations\Models\Admission;
use App\Modules\Operations\Services\StayVisit;
use App\Modules\Patients\Models\Patient;
use App\Modules\Radiology\Exceptions\ImagingException;
use App\Modules\Radiology\Models\ImagingFile;
use App\Modules\Radiology\Models\ImagingReport;
use App\Modules\Radiology\Models\ImagingRequest;
use App\Modules\Radiology\Models\ImagingService;
use App\Modules\Radiology\Models\ImagingStudy;
use App\Modules\Radiology\Services\ImagingBook;
use App\Modules\Radiology\Services\ImagingWorkflow;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImagingController extends Controller
{
    use ScopesToFacilities;

    private const MODALITIES = ['xray', 'ultrasound', 'ct', 'mri', 'ecg', 'mammography', 'fluoroscopy', 'other'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ClinicalAccess $access,
        private readonly ImagingWorkflow $imaging,
        private readonly ImagingBook $book,
        private readonly AuditLogger $audit,
    ) {}

    // ---------------------------------------------------------------- catalogue

    public function services(): JsonResponse
    {
        abort_unless(Gate::any(['imaging-services.manage', 'imaging-requests.create', 'radiology.manage', 'radiology.report']), 403);
        $query = ImagingService::query()->orderBy('name');
        if (! Gate::allows('imaging-services.manage')) {
            $query->where('is_active', true);
        }

        return response()->json(['data' => $query->get()]);
    }

    public function createService(Request $request): JsonResponse
    {
        Gate::authorize('imaging-services.manage');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30', 'alpha_dash'], 'name' => ['required', 'string', 'max:255'], 'modality' => ['required', Rule::in(self::MODALITIES)],
            'body_part' => ['nullable', 'string', 'max:60'], 'preparation_instructions' => ['nullable', 'string', 'max:2000'], 'price_minor' => ['nullable', 'integer', 'min:0'],
        ]);
        abort_if(ImagingService::query()->where('code', $data['code'])->exists(), 422, 'That service code already exists.');

        return response()->json(['data' => ImagingService::query()->create($data)], 201);
    }

    public function updateService(Request $request, string $id): JsonResponse
    {
        Gate::authorize('imaging-services.manage');
        $service = ImagingService::query()->findOrFail($id);
        $service->update($request->validate(['name' => ['sometimes', 'string', 'max:255'], 'is_active' => ['sometimes', 'boolean'],
            'preparation_instructions' => ['nullable', 'string', 'max:2000'], 'price_minor' => ['nullable', 'integer', 'min:0']]));

        return response()->json(['data' => $service]);
    }

    // ---------------------------------------------------------------- requests

    public function index(Request $request): JsonResponse
    {
        abort_unless(Gate::any(['radiology.manage', 'radiology.report', 'imaging-results.view']), 403);
        $data = $request->validate(['status' => ['nullable', 'string', 'max:15'], 'patient_id' => ['nullable', 'string'], 'encounter_id' => ['nullable', 'string'],
            'needs' => ['nullable', Rule::in(['open', 'reported', ...ImagingRequest::STEPS])], 'mine' => ['nullable', 'boolean'], 'counts' => ['nullable', 'boolean']]);
        $query = ImagingRequest::query()->select('imaging_requests.*');
        $this->limitFacilities($query);
        $all = clone $query;
        foreach (['status', 'patient_id', 'encounter_id'] as $f) {
            if (! empty($data[$f])) {
                $query->where($f, $data[$f]);
            }
        }
        if ($request->boolean('mine')) {
            $query->where('ordered_by', $request->user()->id);
        }
        if (! empty($data['needs'])) {
            $query->needing($data['needs']);
        }
        if ($request->boolean('mine') || ! empty($data['patient_id']) || ($data['needs'] ?? null) === 'reported') {      // looking something up: the newest first
            $query->orderByDesc('created_at')->orderByDesc('id');
        } else {
            // The rank is a selected column, not a raw ORDER BY: a cursor leaves raw orders out of its condition, and the next page would then miss older routine requests.
            $query->selectRaw("(case priority when 'stat' then 0 when 'urgent' then 1 else 2 end) as urgency")->orderBy('urgency')->orderBy('created_at')->orderBy('id');
        }
        $page = $query->cursorPaginate(50);
        $page->setCollection($this->book->rows($page->getCollection(), $request->user()));

        // How much waits at each step, for the whole department rather than this page.
        return response()->json($page->toArray() + ($request->boolean('counts') ? ['counts' => collect(['open', ...ImagingRequest::STEPS])->mapWithKeys(fn ($step) => [$step => (clone $all)->needing($step)->count()])] : []));
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('imaging-requests.create');
        $data = $request->validate($this->askRules() + [
            'patient_id' => ['required', 'string'], 'encounter_id' => ['nullable', 'string'],
            'facility_id' => ['required_without:encounter_id', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'external_requester' => ['required_without:encounter_id', 'nullable', 'string', 'max:255'],
        ]);
        $patient = Patient::query()->findOrFail($data['patient_id']);
        abort_unless($patient->status === 'active', 422, 'The patient record is not active.');
        $service = ImagingService::query()->where('is_active', true)->findOrFail($data['service_id']);

        if (! empty($data['encounter_id'])) {
            [$encounter] = $this->access->encounter($request->user(), $data['encounter_id'], 'imaging-requests.create', true);
            abort_unless($encounter->patient_id === $patient->id, 422, 'The encounter belongs to a different patient.');
            abort_unless($encounter->status === 'open', 409, 'The encounter is closed.');
            $facilityId = $encounter->facility_id;
        } else {
            $facilityId = $data['facility_id'];
            abort_unless($this->tenant->membership()->canAccessFacility($facilityId), 404);
        }

        return response()->json(['data' => $this->present($this->ask(['facility_id' => $facilityId, 'encounter_id' => $data['encounter_id'] ?? null,
            'external_requester' => $data['external_requester'] ?? null], $data, $service, $patient, $request->user()), $request)], 201);
    }

    /** For somebody in a bed: written on the visit of the stay, as prescriptions are. */
    public function storeForStay(Request $request, string $admissionId, StayVisit $visits): JsonResponse
    {
        Gate::authorize('imaging-requests.create');
        $stay = Admission::query()->findOrFail($admissionId);
        $this->facilityOr404($stay->facility_id);
        $data = $request->validate($this->askRules());
        $service = ImagingService::query()->where('is_active', true)->findOrFail($data['service_id']);
        $patient = Patient::query()->findOrFail($stay->patient_id);

        // In one step: when the pregnancy question stops the request, no empty visit is left behind.
        $made = DB::transaction(function () use ($visits, $stay, $data, $service, $patient, $request) {
            $visit = $visits->open($stay->id, $request->user(), $this->tenant->membership()->id);

            return $this->ask(['facility_id' => $visit->facility_id, 'encounter_id' => $visit->id], $data, $service, $patient, $request->user());
        });

        return response()->json(['data' => $this->present($made, $request)], 201);
    }

    private function askRules(): array
    {
        return ['service_id' => ['required', 'string'], 'priority' => ['sometimes', Rule::in(['routine', 'urgent', 'stat'])],
            'clinical_indication' => ['required', 'string', 'min:5', 'max:2000'], 'pregnancy_checked' => ['sometimes', 'boolean']];
    }

    private function ask(array $where, array $data, ImagingService $service, Patient $patient, User $by): ImagingRequest
    {
        return $this->imaging->createRequest($where + ['patient_id' => $patient->id, 'priority' => $data['priority'] ?? 'routine',
            'clinical_indication' => $data['clinical_indication'], 'pregnancy_checked' => (bool) ($data['pregnancy_checked'] ?? false)], $service, $patient, $by);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        abort_unless(Gate::any(['radiology.manage', 'radiology.report', 'imaging-results.view']), 403);
        $imagingRequest = $this->find($id);
        $this->audit->record('imaging_request.viewed', ['entity_type' => 'imaging_request', 'entity_id' => $imagingRequest->id, 'facility_id' => $imagingRequest->facility_id]);

        return response()->json(['data' => $this->present($imagingRequest, $request)]);
    }

    public function schedule(Request $request, string $id): JsonResponse
    {
        Gate::authorize('radiology.manage');
        $at = $request->validate(['scheduled_at' => ['required', 'date', 'after:now']])['scheduled_at'];

        return response()->json(['data' => $this->present($this->imaging->schedule($this->find($id), new \DateTimeImmutable($at)), $request)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        abort_unless(Gate::any(['imaging-requests.create', 'radiology.manage']), 403);
        $imagingRequest = $this->find($id);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];
        if (! in_array($imagingRequest->status, ['ordered', 'scheduled'], true)) {
            throw new ImagingException('cannot_cancel', 'A request that has started cannot be cancelled.', 409);
        }
        $imagingRequest->fill(['status' => 'cancelled', 'cancel_reason' => $reason])->save();

        return response()->json(['data' => $this->present($imagingRequest, $request)]);
    }

    // ---------------------------------------------------------------- studies and files

    public function startStudy(Request $request, string $id): JsonResponse
    {
        Gate::authorize('radiology.manage');
        $data = $request->validate(['dicom_study_uid' => ['nullable', 'string', 'max:128', 'regex:/^[0-9.]+$/'], 'technique_notes' => ['nullable', 'string', 'max:1000']]);

        return response()->json(['data' => $this->imaging->startStudy($this->find($id), $request->user(), $data['dicom_study_uid'] ?? null, $data['technique_notes'] ?? null)], 201);
    }

    public function completeStudy(string $studyId): JsonResponse
    {
        Gate::authorize('radiology.manage');

        return response()->json(['data' => $this->imaging->completeStudy($this->findStudy($studyId))]);
    }

    public function uploadFile(Request $request, string $studyId): JsonResponse
    {
        Gate::authorize('radiology.manage');
        $study = $this->findStudy($studyId);
        $request->validate(['file' => ['required', 'file', 'max:51200', 'mimetypes:'.implode(',', array_keys(ImagingWorkflow::FILES))]]);
        $file = $request->file('file');
        $record = $this->imaging->attach($study, $file->getRealPath(), $file->getClientOriginalName(), $file->getMimeType(), $request->user());

        return response()->json(['data' => $record->only(['id', 'study_id', 'original_name', 'mime', 'size_bytes', 'sha256'])], 201);
    }

    public function downloadFile(Request $request, string $fileId): StreamedResponse
    {
        abort_unless(Gate::any(['radiology.manage', 'radiology.report', 'imaging-results.view']), 403);
        $file = ImagingFile::query()->findOrFail($fileId);
        $study = $this->findStudy($file->study_id);
        // Images are available to the ordering team only once a final report exists (radiology staff always).
        if (! Gate::any(['radiology.manage', 'radiology.report'])) {
            $report = ImagingReport::query()->where('study_id', $study->id)->first();
            abort_unless($report && $this->imaging->latestFinal($report), 404);
        }
        // A server whose disk was replaced has the entry but not the file any more.
        abort_unless(Storage::disk('local')->exists($file->storage_path), 410, 'This file is no longer on the server.');
        $this->audit->record('imaging_file.downloaded', ['entity_type' => 'imaging_file', 'entity_id' => $file->id]);

        return Storage::disk('local')->download($file->storage_path, preg_replace('/[^A-Za-z0-9._ -]/', '_', $file->original_name), ['Content-Type' => $file->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    public function removeFile(Request $request, string $fileId): JsonResponse
    {
        Gate::authorize('radiology.manage');
        $file = ImagingFile::query()->findOrFail($fileId);
        $this->findStudy($file->study_id);
        $this->imaging->removeFile($file, $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason']);

        return response()->json(null, 204);
    }

    // ---------------------------------------------------------------- reports

    public function startReport(Request $request, string $studyId): JsonResponse
    {
        Gate::authorize('radiology.report');
        $data = $request->validate(['findings' => ['required', 'string', 'max:20000'], 'impression' => ['required', 'string', 'max:5000']]);
        $report = $this->imaging->startReport($this->findStudy($studyId), $data['findings'], $data['impression'], $request->user());

        return response()->json(['data' => $this->book->report($report, $request->user())], 201);
    }

    public function reviseReport(Request $request, string $id): JsonResponse
    {
        Gate::authorize('radiology.report');
        $data = $request->validate(['findings' => ['required', 'string', 'max:20000'], 'impression' => ['required', 'string', 'max:5000'], 'base_version_no' => ['required', 'integer', 'min:1']]);
        $report = $this->findReport($id);
        $this->imaging->revise($report, $data['findings'], $data['impression'], (int) $data['base_version_no'], $request->user());

        return response()->json(['data' => $this->book->report($report, $request->user())]);
    }

    public function finaliseReport(Request $request, string $id): JsonResponse
    {
        Gate::authorize('radiology.report');
        $report = $this->findReport($id);
        $this->imaging->finalise($report, $request->user());

        return response()->json(['data' => $this->book->report($report, $request->user())]);
    }

    public function amendReport(Request $request, string $id): JsonResponse
    {
        Gate::authorize('radiology.report');
        $data = $request->validate(['findings' => ['required', 'string', 'max:20000'], 'impression' => ['required', 'string', 'max:5000'], 'reason' => ['required', 'string', 'min:10', 'max:500']]);
        $report = $this->findReport($id);
        $this->imaging->amend($report, $data['findings'], $data['impression'], $data['reason'], $request->user());

        return response()->json(['data' => $this->book->report($report, $request->user())]);
    }

    // ---------------------------------------------------------------- internals

    private function find(string $id): ImagingRequest
    {
        $r = ImagingRequest::query()->findOrFail($id);
        abort_unless($this->tenant->membership()->canAccessFacility($r->facility_id), 404);

        return $r;
    }

    private function findStudy(string $id): ImagingStudy
    {
        $study = ImagingStudy::query()->findOrFail($id);
        $this->find($study->request_id);

        return $study;
    }

    private function findReport(string $id): ImagingReport
    {
        $report = ImagingReport::query()->findOrFail($id);
        $this->findStudy($report->study_id);

        return $report;
    }

    private function present(ImagingRequest $r, Request $request): array
    {
        return $this->book->one($r, $request->user());
    }
}
