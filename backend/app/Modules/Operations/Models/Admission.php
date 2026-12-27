<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Admission extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','patient_id','encounter_id','ed_visit_id','ward_id','bed_id','attending_membership_id','source','reason'];

    protected function casts(): array
    {
        return ['reason'=>'encrypted','discharge_summary'=>'encrypted','admitted_at'=>'datetime','discharged_at'=>'datetime'];
    }

    protected function auditClear(): ?array
    {
        return array_values(array_diff(array_merge($this->getFillable(), ['ward_encounter_id','status','number','bed_id','ward_id','discharge_type','triage_category','phase']), ['reason','complaint','notes','licence_number','discharge_summary','temp_label','procedure_name','laterality','type']));
    }
}
