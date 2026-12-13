<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Shift extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','membership_id','starts_at','ends_at','kind'];

    protected function casts(): array
    {
        return ['starts_at'=>'datetime','ends_at'=>'datetime'];
    }

    protected function auditClear(): ?array
    {
        return array_values(array_diff(array_merge($this->getFillable(), ['status','number','bed_id','ward_id','discharge_type','triage_category','phase']), ['reason','complaint','notes','licence_number','discharge_summary','temp_label','procedure_name','laterality','type']));
    }
}
