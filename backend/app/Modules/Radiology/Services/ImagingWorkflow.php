<?php

namespace App\Modules\Radiology\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Communication\Services\Notifier;
use App\Modules\Patients\Models\Patient;
use App\Modules\Radiology\Exceptions\ImagingException;
use App\Modules\Radiology\Models\ImagingFile;
use App\Modules\Radiology\Models\ImagingReport;
use App\Modules\Radiology\Models\ImagingReportSignature;
use App\Modules\Radiology\Models\ImagingReportVersion;
use App\Modules\Radiology\Models\ImagingRequest;
use App\Modules\Radiology\Models\ImagingService;
use App\Modules\Radiology\Models\ImagingStudy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImagingWorkflow
{
    /** Modalities that use ionising radiation. */
    public const IONISING = ['xray', 'ct', 'mammography', 'fluoroscopy'];

    /** The kinds of file that can be kept, and how each is named on the disk. */
    public const FILES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'application/dicom' => 'dcm'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * For ionising imaging of a female patient aged 12-55 the requester must confirm that pregnancy status was
     * considered. This is an acknowledgement checkpoint, not a clinical decision.
     */
    public function createRequest(array $data, ImagingService $service, Patient $patient, User $actor): ImagingRequest
    {
        if ($this->needsPregnancyCheck($service, $patient) && empty($data['pregnancy_checked'])) {
            throw new ImagingException('pregnancy_check_required', 'Confirm that pregnancy status has been considered before requesting ionising imaging.', 422);
        }

        $request = new ImagingRequest($data + ['service_id' => $service->id, 'service_name' => $service->name, 'price_minor' => $service->price_minor,
            'ordered_by' => $actor->id, 'status' => 'ordered']);
        $request->save();
        if ($request->priority === 'stat') {
            Notifier::safely(fn () => app(Notifier::class)->toPermission('radiology.manage', $request->facility_id, 'imaging_request', 'An immediate imaging request', 'Open Radiology to see it.', 'imaging_request', $request->id, $actor->id));
        }

        return $request;
    }

    public function needsPregnancyCheck(ImagingService $service, Patient $patient): bool
    {
        $age = $patient->date_of_birth?->age;

        return in_array($service->modality, self::IONISING, true) && $patient->sex === 'female' && ($age === null || ($age >= 12 && $age <= 55));
    }

    /** Keep a picture or document with the examination. Whoever calls this has looked at what kind of file it is. */
    public function attach(ImagingStudy $study, string $file, string $name, string $mime, User $by): ImagingFile
    {
        // Images must not appear after the signed report that is meant to cover them.
        if (ImagingReport::query()->where('study_id', $study->id)->exists()) {
            throw new ImagingException('report_exists', 'A report already exists for this study. Files can no longer be added; request an amendment instead.', 409);
        }
        $path = Storage::disk('local')->putFileAs("imaging/{$study->organization_id}/{$study->id}", new File($file), Str::ulid().'.'.self::FILES[$mime]);
        $record = ImagingFile::query()->create(['study_id' => $study->id, 'original_name' => mb_substr(basename($name), 0, 200), 'mime' => $mime, 'size_bytes' => filesize($file),
            'sha256' => hash_file('sha256', $file), 'storage_path' => $path, 'uploaded_by' => $by->id]);
        $this->audit->record('imaging_file.uploaded', ['entity_type' => 'imaging_file', 'entity_id' => $record->id, 'changes' => ['study_id' => $study->id, 'sha256' => $record->sha256]]);

        return $record;
    }

    /** Take back a file that was attached by mistake, for example another patient's. Only while no report was written from it. */
    public function removeFile(ImagingFile $file, string $reason): void
    {
        DB::transaction(function () use ($file, $reason) {
            ImagingStudy::query()->whereKey($file->study_id)->lockForUpdate()->firstOrFail();
            if (ImagingReport::query()->where('study_id', $file->study_id)->exists()) {
                throw new ImagingException('report_exists', 'A report was written with this file, so it stays with the examination. Correct the report instead.', 409);
            }
            $file->delete();
            $this->audit->record('imaging_file.removed', ['entity_type' => 'imaging_file', 'entity_id' => $file->id, 'justification' => $reason,
                'changes' => ['study_id' => $file->study_id, 'sha256' => $file->sha256]]);
        });
        Storage::disk('local')->delete($file->storage_path);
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
            $this->tellWhoAsked($study, $radiologist, 'An imaging report is ready', 'Open the request to read it.');

            return $signature;
        });
    }

    private function tellWhoAsked(ImagingStudy $study, User $by, string $title, string $body): void
    {
        $request = ImagingRequest::query()->findOrFail($study->request_id);
        if ($request->ordered_by && (int) $request->ordered_by !== $by->id) {
            Notifier::safely(fn () => app(Notifier::class)->toUser((int) $request->ordered_by, 'imaging_report', $title, $body, 'imaging_request', $request->id, $request->facility_id));
        }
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
            $this->tellWhoAsked(ImagingStudy::query()->findOrFail($report->study_id), $radiologist, 'An imaging report was changed', 'It replaces the report you may have read already. Open the request to see what changed and why.');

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
