<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class CarePlan extends TenantRecord
{
    use Auditable;

    protected $fillable = ['patient_id','encounter_id','title','goals','status','created_by'];


    protected function auditClear(): ?array
    {
        return ['encounter_id','created_by'];
    }
}
