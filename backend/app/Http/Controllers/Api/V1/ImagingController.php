<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Clinical\Services\ClinicalAccess;
use App\Modules\Patients\Models\Patient;
use App\Modules\Radiology\Exceptions\ImagingException;
use App\Modules\Radiology\Models\ImagingFile;
use App\Modules\Radiology\Models\ImagingReport;
use App\Modules\Radiology\Models\ImagingReportSignature;
use App\Modules\Radiology\Models\ImagingReportVersion;
use App\Modules\Radiology\Models\ImagingRequest;
use App\Modules\Radiology\Models\ImagingService;
use App\Modules\Radiology\Models\ImagingStudy;
use App\Modules\Radiology\Services\ImagingWorkflow;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImagingController extends Controller
{
    private const MODALITIES = ['xray', 'ultrasound', 'ct', 'mri', 'ecg', 'mammography', 'fluoroscopy', 'other'];

    private const MIME_TO_EXT = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'application/dicom' => 'dcm'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ClinicalAccess $access,
        private readonly ImagingWorkflow $imaging,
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
        $query = ImagingRequest::query()->orderByRaw("case priority when 'stat' then 0 when 'urgent' then 1 else 2 end")->orderBy('created_at');
        if (($ids = $this->tenant->membership()->accessibleFacilityIds()) !== null) {
            $query->whereIn('facility_id', $ids);
        }
        foreach (['status', 'patient_id'] as $f) {
            if ($request->filled($f)) {
                $query->where($f, $request->string($f));
            }
        }
        $page = $query->cursorPaginate(50);
        $page->through(fn (ImagingRequest $r) => $r->only(['id', 'patient_id', 'facility_id', 'service_name', 'priority', 'status', 'scheduled_at', 'created_at']));

        return response()->json($page);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('imaging-requests.create');
        $data = $request->validate([
            'patient_id' => ['required', 'string'], 'service_id' => ['required', 'string'], 'encounter_id' => ['nullable', 'string'],
            'facility_id' => ['required_without:encounter_id', Rule::exists('facilities', 'id')->where('organization_id', $this->tenant->id())],
            'external_requester' => ['required_without:encounter_id', 'nullable', 'string', 'max:255'],
            'priority' => ['sometimes', Rule::in(['routine', 'urgent', 'stat'])],
            'clinical_indication' => ['required', 'string', 'min:5', 'max:2000'], 'pregnancy_checked' => ['sometimes', 'boolean'],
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

        $imagingRequest = $this->imaging->createRequest([
            'facility_id' => $facilityId, 'patient_id' => $patient->id, 'encounter_id' => $data['encounter_id'] ?? null,
            'external_requester' => $data['external_requester'] ?? null, 'priority' => $data['priority'] ?? 'routine',
            'clinical_indication' => $data['clinical_indication'], 'pregnancy_checked' => (bool) ($data['pregnancy_checked'] ?? false),
        ], $service, $patient, $request->user());

        return response()->json(['data' => $this->present($imagingRequest, $request)], 201);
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
        // Images must not appear after the signed report that is meant to cover them.
        if (ImagingReport::query()->where('study_id', $study->id)->exists()) {
            throw new ImagingException('report_exists', 'A report already exists for this study. Files can no longer be added; request an amendment instead.', 409);
        }
        $request->validate(['file' => ['required', 'file', 'max:51200', 'mimetypes:application/pdf,image/jpeg,image/png,application/dicom']]);
        $file = $request->file('file');
        $ext = self::MIME_TO_EXT[$file->getMimeType()] ?? abort(422, 'Unsupported file type.');
        $path = Storage::disk('local')->putFileAs("imaging/{$study->organization_id}/{$study->id}", $file, (string) Str::ulid().'.'.$ext);

        $record = ImagingFile::query()->create(['study_id' => $study->id, 'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 200),
            'mime' => $file->getMimeType(), 'size_bytes' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getRealPath()),
            'storage_path' => $path, 'uploaded_by' => $request->user()->id]);

        $this->audit->record('imaging_file.uploaded', ['entity_type' => 'imaging_file', 'entity_id' => $record->id, 'changes' => ['study_id' => $study->id, 'sha256' => $record->sha256]]);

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
        $this->audit->record('imaging_file.downloaded', ['entity_type' => 'imaging_file', 'entity_id' => $file->id]);

        return Storage::disk('local')->download($file->storage_path, preg_replace('/[^A-Za-z0-9._ -]/', '_', $file->original_name), ['Content-Type' => $file->mime, 'X-Content-Type-Options' => 'nosniff']);
    }

    // ---------------------------------------------------------------- reports

    public function startReport(Request $request, string $studyId): JsonResponse
    {
        Gate::authorize('radiology.report');
        $data = $request->validate(['findings' => ['required', 'string', 'max:20000'], 'impression' => ['required', 'string', 'max:5000']]);
        $report = $this->imaging->startReport($this->findStudy($studyId), $data['findings'], $data['impression'], $request->user());

        return response()->json(['data' => $this->presentReport($report, true)], 201);
    }

    public function reviseReport(Request $request, string $id): JsonResponse
    {
        Gate::authorize('radiology.report');
        $data = $request->validate(['findings' => ['required', 'string', 'max:20000'], 'impression' => ['required', 'string', 'max:5000'], 'base_version_no' => ['required', 'integer', 'min:1']]);
        $report = $this->findReport($id);
        $this->imaging->revise($report, $data['findings'], $data['impression'], (int) $data['base_version_no'], $request->user());

        return response()->json(['data' => $this->presentReport($report, true)]);
    }

    public function finaliseReport(Request $request, string $id): JsonResponse
    {
        Gate::authorize('radiology.report');
        $report = $this->findReport($id);
        $this->imaging->finalise($report, $request->user());

        return response()->json(['data' => $this->presentReport($report, true)]);
    }

    public function amendReport(Request $request, string $id): JsonResponse
    {
        Gate::authorize('radiology.report');
        $data = $request->validate(['findings' => ['required', 'string', 'max:20000'], 'impression' => ['required', 'string', 'max:5000'], 'reason' => ['required', 'string', 'min:10', 'max:500']]);
        $report = $this->findReport($id);
        $this->imaging->amend($report, $data['findings'], $data['impression'], $data['reason'], $request->user());

        return response()->json(['data' => $this->presentReport($report, true)]);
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
        $study = ImagingStudy::query()->where('request_id', $r->id)->first();
        $report = $study ? ImagingReport::query()->where('study_id', $study->id)->first() : null;
        $reporter = $request->user()->can('radiology.report');

        return $r->only(['id', 'patient_id', 'facility_id', 'encounter_id', 'service_id', 'service_name', 'priority', 'status', 'clinical_indication',
            'pregnancy_checked', 'scheduled_at', 'cancel_reason', 'created_at'])
            + ['study' => $study, 'files' => $study ? ImagingFile::query()->where('study_id', $study->id)->get(['id', 'original_name', 'mime', 'size_bytes']) : [],
                'report' => $report ? $this->presentReport($report, $reporter) : null];
    }

    /** Radiologists see drafts; everyone else sees only the newest SIGNED version. */
    private function presentReport(ImagingReport $report, bool $includeDrafts): ?array
    {
        $version = $includeDrafts ? $this->imaging->latest($report) : $this->imaging->latestFinal($report);
        if (! $version) {
            return ['id' => $report->id, 'status' => 'pending'];
        }
        $out = ['id' => $report->id, 'version_no' => $version->version_no, 'findings' => $version->findings, 'impression' => $version->impression,
            'final' => $this->imaging->isSigned($version), 'kind' => $version->kind, 'radiologist_user_id' => $report->radiologist_user_id];
        if ($includeDrafts) {
            $out['versions'] = ImagingReportVersion::query()->where('report_id', $report->id)->orderBy('version_no')->get()->map(fn ($v) => [
                'version_no' => $v->version_no, 'kind' => $v->kind, 'amendment_reason' => $v->amendment_reason, 'findings' => $v->findings,
                'impression' => $v->impression, 'signed' => ImagingReportSignature::query()->where('version_id', $v->id)->exists()]);
        }

        return $out;
    }
}
