<?php

namespace App\Modules\Radiology\Contracts;

use App\Modules\Radiology\Models\ImagingStudy;

/**
 * Boundary for PACS / DICOM integrations (DICOMweb: QIDO-RS, WADO-RS, STOW-RS; or a vendor API).
 *
 * STATUS: contract only. No PACS is connected. Studies already carry `dicom_study_uid` so a later adapter can
 * link a performed study to its images without a schema change; until then images are attached as files.
 */
interface PacsAdapter
{
    public function name(): string;

    /** Short-lived URL a viewer can use to open the study, or null when the PACS has no such study. */
    public function viewerUrl(ImagingStudy $study): ?string;

    /** Whether the PACS currently holds images for the study's DICOM Study Instance UID. */
    public function hasImages(ImagingStudy $study): bool;
}
