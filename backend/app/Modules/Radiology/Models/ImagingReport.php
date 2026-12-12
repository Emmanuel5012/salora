<?php

namespace App\Modules\Radiology\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class ImagingReport extends TenantRecord
{
    use Auditable;

    protected $fillable = ['study_id','radiologist_user_id'];


    protected function auditClear(): ?array
    {
        return ['study_id','radiologist_user_id'];
    }
}
