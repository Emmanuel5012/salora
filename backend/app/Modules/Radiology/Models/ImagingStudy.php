<?php

namespace App\Modules\Radiology\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class ImagingStudy extends TenantRecord
{
    use Auditable;

    protected $fillable = ['request_id','performed_by','started_at','completed_at','dicom_study_uid','technique_notes'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime','completed_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['request_id','performed_by','started_at','completed_at','dicom_study_uid'];
    }
}
