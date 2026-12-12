<?php

namespace App\Modules\Scheduling\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class DoctorSchedule extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','department_id','provider_membership_id','weekday','start_time','end_time','slot_minutes','valid_from','valid_to','is_active'];

    protected function casts(): array
    {
        return ['valid_from' => 'date:Y-m-d', 'valid_to' => 'date:Y-m-d', 'is_active' => 'boolean'];
    }
}
