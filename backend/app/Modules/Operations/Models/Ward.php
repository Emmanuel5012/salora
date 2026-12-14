<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Ward extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','name','type','is_active','daily_rate_minor'];

    protected function casts(): array
    {
        return ['is_active'=>'boolean'];
    }

    protected function auditClear(): ?array
    {
        return array_values(array_diff(array_merge($this->getFillable(), ['status','number','bed_id','ward_id','discharge_type','triage_category','phase']), ['reason','complaint','notes','licence_number','discharge_summary','temp_label','procedure_name','laterality','type']));
    }
}
