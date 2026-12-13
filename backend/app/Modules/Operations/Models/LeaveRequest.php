<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class LeaveRequest extends TenantRecord
{
    use Auditable;

    protected $fillable = ['membership_id','type','starts_on','ends_on','reason'];

    protected function casts(): array
    {
        return ['starts_on'=>'date:Y-m-d','ends_on'=>'date:Y-m-d','decided_at'=>'datetime'];
    }

    protected function auditClear(): ?array
    {
        return array_values(array_diff(array_merge($this->getFillable(), ['status','number','bed_id','ward_id','discharge_type','triage_category','phase']), ['reason','complaint','notes','licence_number','discharge_summary','temp_label','procedure_name','laterality','type']));
    }
}
