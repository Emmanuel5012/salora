<?php

namespace App\Modules\Radiology\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Patients\Models\Patient;
use App\Modules\Radiology\Exceptions\ImagingException;
use App\Modules\Radiology\Models\ImagingReport;
use App\Modules\Radiology\Models\ImagingReportSignature;
use App\Modules\Radiology\Models\ImagingReportVersion;
use App\Modules\Radiology\Models\ImagingRequest;
use App\Modules\Radiology\Models\ImagingService;
use App\Modules\Radiology\Models\ImagingStudy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ImagingWorkflow
{
    /** Modalities that use ionising radiation. */
    public const IONISING = ['xray', 'ct', 'mammography', 'fluoroscopy'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * For ionising imaging of a female patient aged 12-55 the requester must confirm that pregnancy status was
     * considered. This is an acknowledgement checkpoint, not a clinical decision.
     */
    public function createRequest(array $data, ImagingService $service, Patient $patient, User $actor): ImagingRequest
    {
        $needsCheck = in_array($service->modality, self::IONISING, true) && $patient->sex === 'female'
            && $patient->date_of_birth->age >= 12 && $patient->date_of_birth->age <= 55;
        if ($needsCheck && empty($data['pregnancy_checked'])) {
            throw new ImagingException('pregnancy_check_required', 'Confirm that pregnancy status has been considered before requesting ionising imaging.', 422);
        }

        $request = new ImagingRequest($data + ['service_id' => $service->id, 'service_name' => $service->name, 'price_minor' => $service->price_minor,
            'ordered_by' => $actor->id, 'status' => 'ordered']);
        $request->save();

        return $request;
    }

    public function schedule(ImagingRequest $request, \DateTimeInterface $at): ImagingRequest
    {
        if (! in_array($request->status, ['ordered', 'scheduled'], true)) {
            throw new ImagingException('invalid_transition', "A {$request->status} request cannot be scheduled.", 409);
        }
        $request->fill(['status' => 'scheduled', 'scheduled_at' => $at])->save();

        return $request;
    }

    public function startStudy(ImagingRequest $request, User $actor, ?string $dicomUid, ?string $notes): ImagingStudy
    {
        if (! in_array($request->status, ['ordered', 'scheduled'], true)) {
            throw new ImagingException('invalid_transition', "A {$request->status} request cannot start a study.", 409);
        }

        try {
            return DB::transaction(function () use ($request, $actor, $dicomUid, $notes) {
                $study = ImagingStudy::query()->create(['request_id' => $request->id, 'performed_by' => $actor->id, 'started_at' => now(),
                    'dicom_study_uid' => $dicomUid, 'technique_notes' => $notes]);
                $request->forceFill(['status' => 'in_progress'])->save();

                return $study;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ImagingException('invalid_transition', 'A study has already been started for this request.', 409);
        }
    }

    public function completeStudy(ImagingStudy $study): ImagingStudy
    {
        if ($study->completed_at) {
            throw new ImagingException('invalid_transition', 'The study is already complete.', 409);
        }
        $study->forceFill(['completed_at' => now()])->save();
        ImagingRequest::query()->whereKey($study->request_id)->update(['status' => 'performed']);

        return $study;
    }

    // ------------------------------------------------------------------ reports (same discipline as clinical notes)

    public function startReport(ImagingStudy $study, string $findings, string $impression, User $radiologist): ImagingReport
    {
        if (! $study->completed_at) {
            throw new ImagingException('study_not_complete', 'Complete the study before reporting.', 409);
        }
        if (ImagingReport::query()->where('study_id', $study->id)->exists()) {
            throw new ImagingException('report_exists', 'A report already exists for this study.', 409);
        }

        try {
            return DB::transaction(function () use ($study, $findings, $impression, $radiologist) {
                $report = ImagingReport::query()->create(['study_id' => $study->id, 'radiologist_user_id' => $radiologist->id]);
                $this->version($report, 1, $findings, $impression, 'draft', null, $radiologist);

                return $report;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ImagingException('report_exists', 'A report already exists for this study.', 409);
        }
    }

    public function revise(ImagingReport $report, string $findings, string $impression, int $baseVersionNo, User $author): ImagingReportVersion
    {
        if ($report->radiologist_user_id !== $author->id) {
            throw new ImagingException('not_author', 'Only the reporting radiologist can revise this draft.', 403);
        }

        return DB::transaction(function () use ($report, $findings, $impression, $baseVersionNo, $author) {
            $latest = $this->latest($report);
            if ($this->isSigned($latest)) {
                throw new ImagingException('report_final', 'This report is final. Use an amendment.', 409);
            }
            if ($latest->version_no !== $baseVersionNo) {
                throw new ImagingException('stale_version', 'The report changed since you opened it.', 409, ['current_version_no' => $latest->version_no]);
            }

            return $this->version($report, $latest->version_no + 1, $findings, $impression, 'draft', null, $author);
        });
    }

    /** Radiologist verification: signs the latest draft and finalises the report. */
    public function finalise(ImagingReport $report, User $radiologist): ImagingReportSignature
    {
        if ($report->radiologist_user_id !== $radiologist->id) {
            throw new ImagingException('not_author', 'Only the reporting radiologist can finalise this report.', 403);
        }

        return DB::transaction(function () use ($report, $radiologist) {
            $latest = $this->latest($report);
            if ($this->isSigned($latest)) {
                throw new ImagingException('already_final', 'This report is already final.', 409);
            }
            $signature = $this->sign($latest, $radiologist);
            $study = ImagingStudy::query()->findOrFail($report->study_id);
            ImagingRequest::query()->whereKey($study->request_id)->update(['status' => 'reported']);
            $this->audit->record('imaging_report.finalised', ['entity_type' => 'imaging_report', 'entity_id' => $report->id,
                'changes' => ['version_no' => $latest->version_no]]);

            return $signature;
        });
    }

    public function amend(ImagingReport $report, string $findings, string $impression, string $reason, User $radiologist): ImagingReportVersion
    {
        return DB::transaction(function () use ($report, $findings, $impression, $reason, $radiologist) {
            $latest = $this->latest($report);
            if (! $this->isSigned($latest)) {
                throw new ImagingException('not_final', 'Only a final report can be amended.', 409);
            }
            $version = $this->version($report, $latest->version_no + 1, $findings, $impression, 'amendment', $reason, $radiologist);
            $this->sign($version, $radiologist);
            $this->audit->record('imaging_report.amended', ['entity_type' => 'imaging_report', 'entity_id' => $report->id, 'justification' => $reason,
                'changes' => ['new_version_no' => $version->version_no]]);

            return $version;
        });
    }

    public function latest(ImagingReport $report): ImagingReportVersion
    {
        return ImagingReportVersion::query()->where('report_id', $report->id)->orderByDesc('version_no')->firstOrFail();
    }

    /** The newest SIGNED version: what ordering clinicians are allowed to see. */
    public function latestFinal(ImagingReport $report): ?ImagingReportVersion
    {
        return ImagingReportVersion::query()->where('report_id', $report->id)
            ->whereIn('id', ImagingReportSignature::query()->select('version_id'))->orderByDesc('version_no')->first();
    }

    public function isSigned(ImagingReportVersion $version): bool
    {
        return ImagingReportSignature::query()->where('version_id', $version->id)->exists();
    }

    private function version(ImagingReport $report, int $no, string $findings, string $impression, string $kind, ?string $reason, User $author): ImagingReportVersion
    {
        try {
            return ImagingReportVersion::query()->create(['report_id' => $report->id, 'version_no' => $no, 'findings' => $findings, 'impression' => $impression,
                'kind' => $kind, 'amendment_reason' => $reason, 'author_user_id' => $author->id]);
        } catch (UniqueConstraintViolationException) {
            throw new ImagingException('stale_version', 'The report was changed at the same time. Reload and retry.', 409);
        }
    }

    private function sign(ImagingReportVersion $version, User $signer): ImagingReportSignature
    {
        return ImagingReportSignature::query()->create(['version_id' => $version->id, 'signed_by' => $signer->id, 'signed_at' => now()]);
    }
}
