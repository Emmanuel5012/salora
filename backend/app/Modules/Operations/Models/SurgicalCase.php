<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class SurgicalCase extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','patient_id','theatre_id','procedure_name','laterality','scheduled_start','scheduled_end','surgeon_membership_id','anaesthetist_membership_id','notes','created_by'];

    protected function casts(): array
    {
        return ['notes'=>'encrypted','consent_confirmed'=>'boolean','scheduled_start'=>'datetime','scheduled_end'=>'datetime','actual_start'=>'datetime','actual_end'=>'datetime'];
    }

    protected function auditClear(): ?array
    {
        return array_values(array_diff(array_merge($this->getFillable(), ['status','number','bed_id','ward_id','discharge_type','triage_category','phase']), ['reason','complaint','notes','licence_number','discharge_summary','temp_label','procedure_name','laterality','type']));
    }
}
