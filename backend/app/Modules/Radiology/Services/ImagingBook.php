<?php

namespace App\Modules\Radiology\Services;

use App\Models\User;
use App\Modules\Patients\Models\Patient;
use App\Modules\Radiology\Models\ImagingFile;
use App\Modules\Radiology\Models\ImagingReport;
use App\Modules\Radiology\Models\ImagingReportSignature;
use App\Modules\Radiology\Models\ImagingReportVersion;
use App\Modules\Radiology\Models\ImagingRequest;
use App\Modules\Radiology\Models\ImagingService;
use App\Modules\Radiology\Models\ImagingStudy;
use Illuminate\Support\Collection;

/** Imaging requests as the department and the ward read them: names in place of ids, what each one waits for, and what the reader may do next. */
class ImagingBook
{
    public function __construct(private readonly ImagingWorkflow $imaging) {}

    /** One line for each request. @param Collection<int, ImagingRequest> $requests */
    public function rows(Collection $requests, User $reader): Collection
    {
        $modality = ImagingService::query()->whereIn('id', $requests->pluck('service_id'))->pluck('modality', 'id');
        $studies = ImagingStudy::query()->whereIn('request_id', $requests->pluck('id'))->get()->keyBy('request_id');
        $reports = ImagingReport::query()->whereIn('study_id', $studies->pluck('id'))->get()->keyBy('study_id');
        $people = $this->people([...$requests->pluck('ordered_by'), ...$reports->pluck('radiologist_user_id')]);
        $patients = $reader->can('patients.view') ? Patient::query()->whereIn('id', $requests->pluck('patient_id')->unique())->get()->keyBy('id') : collect();

        return $requests->map(function (ImagingRequest $r) use ($modality, $studies, $reports, $people, $patients, $reader) {
            $study = $studies->get($r->id);
            $report = $study ? $reports->get($study->id) : null;
            $patient = $patients->get($r->patient_id);

            return $r->only(['id', 'patient_id', 'facility_id', 'encounter_id', 'service_name', 'priority', 'status', 'scheduled_at', 'created_at']) + [
                'urgency' => $r->urgency === null ? null : (int) $r->urgency,      // the next page starts from it
                'modality' => $modality[$r->service_id] ?? null, 'needs' => $this->needs($r, $report !== null),
                'patient' => $patient ? ['id' => $patient->id, 'mrn' => $patient->mrn, 'name' => $patient->fullName()] : null,
                'asked_by' => $people[$r->ordered_by] ?? $r->external_requester,
                'examined_at' => $study?->completed_at, 'reporter' => $report ? ($people[$report->radiologist_user_id] ?? null) : null,
                'my_report' => $report?->radiologist_user_id === $reader->id,
            ];
        });
    }

    /** One request with everything that was done for it. */
    public function one(ImagingRequest $r, User $reader): array
    {
        $service = ImagingService::query()->find($r->service_id);
        $study = ImagingStudy::query()->where('request_id', $r->id)->first();
        $files = $study ? ImagingFile::query()->where('study_id', $study->id)->orderBy('id')->get() : collect();
        $report = $study ? ImagingReport::query()->where('study_id', $study->id)->first() : null;
        $people = $this->people([$r->ordered_by, $study?->performed_by, ...$files->pluck('uploaded_by')]);
        $patient = Patient::query()->find($r->patient_id);
        $works = $reader->can('radiology.manage') || $reader->can('radiology.report');

        return $r->only(['id', 'patient_id', 'facility_id', 'encounter_id', 'service_id', 'service_name', 'priority', 'status', 'clinical_indication',
            'pregnancy_checked', 'scheduled_at', 'cancel_reason', 'external_requester', 'created_at']) + [
                'modality' => $service?->modality, 'body_part' => $service?->body_part, 'preparation' => $service?->preparation_instructions,
                // Whoever starts the examination has to know that this was asked, and what was answered.
                'pregnancy_matters' => $service !== null && $patient !== null && $this->imaging->needsPregnancyCheck($service, $patient),
                'needs' => $this->needs($r, $report !== null),
                'patient' => $patient && $reader->can('patients.view') ? ['id' => $patient->id, 'mrn' => $patient->mrn, 'name' => $patient->fullName(),
                    'date_of_birth' => $patient->date_of_birth?->toDateString(), 'sex' => $patient->sex] : null,
                'asked_by' => $people[$r->ordered_by] ?? $r->external_requester,
                'study' => $study ? $study->toArray() + ['performed_by_name' => $people[$study->performed_by] ?? null] : null,
                // Whoever asked gets the pictures together with the signed report, so nobody is offered one that would be refused.
                'files' => ! $works && ! ($report && $this->imaging->latestFinal($report)) ? [] : $files->map(fn ($f) => $f->only(['id', 'original_name', 'mime', 'size_bytes', 'created_at']) + ['uploaded_by_name' => $people[$f->uploaded_by] ?? null])->values(),
                'report' => $report ? $this->report($report, $reader) : null,
                'allowed' => $this->allowed($r, $study, $report, $reader),
            ];
    }

    /** Radiologists see drafts; everyone else sees only the newest SIGNED version. */
    public function report(ImagingReport $report, User $reader): array
    {
        $includeDrafts = $reader->can('radiology.report');
        $version = $includeDrafts ? $this->imaging->latest($report) : $this->imaging->latestFinal($report);
        if (! $version) {
            return ['id' => $report->id, 'status' => 'pending'];
        }
        $versions = ImagingReportVersion::query()->where('report_id', $report->id)->orderBy('version_no')->get();
        $signatures = ImagingReportSignature::query()->whereIn('version_id', $versions->pluck('id'))->get()->keyBy('version_id');
        $people = $this->people([$report->radiologist_user_id, ...$versions->pluck('author_user_id'), ...$signatures->pluck('signed_by')]);
        $signature = $signatures->get($version->id);
        $out = ['id' => $report->id, 'version_no' => $version->version_no, 'findings' => $version->findings, 'impression' => $version->impression,
            'final' => $signature !== null, 'kind' => $version->kind, 'amendment_reason' => $version->amendment_reason, 'radiologist_user_id' => $report->radiologist_user_id,
            'radiologist_name' => $people[$report->radiologist_user_id] ?? null, 'signed_by_name' => $people[$signature?->signed_by] ?? null, 'signed_at' => $signature?->signed_at];
        if ($includeDrafts) {
            $out['versions'] = $versions->map(fn ($v) => ['version_no' => $v->version_no, 'kind' => $v->kind, 'amendment_reason' => $v->amendment_reason, 'findings' => $v->findings,
                'impression' => $v->impression, 'signed' => $signatures->has($v->id), 'author_name' => $people[$v->author_user_id] ?? null, 'created_at' => $v->created_at]);
        }

        return $out;
    }

    /** What the request waits for, or null when nothing is left to do. */
    private function needs(ImagingRequest $r, bool $hasReport): ?string
    {
        return match ($r->status) {
            'ordered', 'scheduled' => 'examine', 'in_progress' => 'finish', 'performed' => $hasReport ? 'sign' : 'report', default => null,
        };
    }

    /** The same conditions as ImagingWorkflow checks, so that no button leads to a refusal. @return array<string, bool> */
    private function allowed(ImagingRequest $r, ?ImagingStudy $study, ?ImagingReport $report, User $reader): array
    {
        $works = $reader->can('radiology.manage');
        $reports = $reader->can('radiology.report');
        $early = in_array($r->status, ['ordered', 'scheduled'], true);
        $signed = $report !== null && $this->imaging->isSigned($this->imaging->latest($report));

        return ['book' => $early && $works, 'start' => $early && $works, 'cancel' => $early && ($works || $reader->can('imaging-requests.create')),
            'attach' => $study !== null && $report === null && $works, 'finish' => $study !== null && $study->completed_at === null && $works,
            'report' => $study?->completed_at !== null && $report === null && $reports, 'change' => $report !== null && ! $signed && $reports && $report->radiologist_user_id === $reader->id,
            'amend' => $signed && $reports];
    }

    /** @return Collection<int, string> names by user id */
    private function people(array $ids): Collection
    {
        return User::query()->whereIn('id', collect($ids)->filter()->unique()->values())->pluck('name', 'id');
    }
}
