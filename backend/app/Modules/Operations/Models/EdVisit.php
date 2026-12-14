<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class EdVisit extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','patient_id','temp_label','arrival_mode','complaint','registered_by','died_at','cause_of_death','death_certified_by'];

    protected function casts(): array
    {
        return ['complaint'=>'encrypted','cause_of_death'=>'encrypted','died_at'=>'datetime','arrived_at'=>'datetime','triaged_at'=>'datetime','treatment_started_at'=>'datetime','closed_at'=>'datetime'];
    }

    protected function auditClear(): ?array
    {
        return array_values(array_diff(array_merge($this->getFillable(), ['status','number','bed_id','ward_id','discharge_type','triage_category','phase']), ['reason','complaint','notes','licence_number','discharge_summary','temp_label','procedure_name','laterality','type','cause_of_death']));
    }
}
