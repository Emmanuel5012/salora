<?php

namespace App\Modules\Radiology\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class ImagingFile extends TenantRecord
{
    use Auditable;

    protected $fillable = ['study_id','original_name','mime','size_bytes','sha256','storage_path','uploaded_by'];


    protected function auditClear(): ?array
    {
        return ['study_id','mime','size_bytes','sha256'];
    }
}
