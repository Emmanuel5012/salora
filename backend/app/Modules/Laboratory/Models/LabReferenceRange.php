<?php

namespace App\Modules\Laboratory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class LabReferenceRange extends TenantRecord
{
    use Auditable;

    protected $fillable = ['parameter_id','sex','age_min_days','age_max_days','low','high','critical_low','critical_high','text_range'];

    protected function casts(): array
    {
        return ['low' => 'float','high' => 'float','critical_low' => 'float','critical_high' => 'float'];
    }

    protected function auditClear(): ?array
    {
        return ['parameter_id','sex','age_min_days','age_max_days','low','high','critical_low','critical_high','text_range'];
    }
}
