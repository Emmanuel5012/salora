<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class NursingAssessment extends TenantRecord
{
    use Auditable;

    protected $fillable = ['encounter_id','patient_id','tool','items','score','band','note','assessed_at','assessed_by','entered_in_error','error_reason'];

    protected function casts(): array
    {
        return ['items' => 'array', 'note' => 'encrypted', 'assessed_at' => 'datetime', 'entered_in_error' => 'boolean', 'score' => 'integer'];
    }

    protected function auditClear(): ?array
    {
        return ['encounter_id','patient_id','tool','score','band','assessed_at','assessed_by','entered_in_error'];
    }
}
