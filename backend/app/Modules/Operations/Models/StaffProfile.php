<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class StaffProfile extends TenantRecord
{
    use Auditable;

    protected $fillable = ['membership_id','job_title','department_id','employment_type','hired_on','licence_body','licence_number','licence_expires_on'];

    protected function casts(): array
    {
        return ['licence_number'=>'encrypted','hired_on'=>'date:Y-m-d','licence_expires_on'=>'date:Y-m-d'];
    }

    protected function auditClear(): ?array
    {
        return array_values(array_diff(array_merge($this->getFillable(), ['status','number','bed_id','ward_id','discharge_type','triage_category','phase']), ['reason','complaint','notes','licence_number','discharge_summary','temp_label','procedure_name','laterality','type']));
    }
}
