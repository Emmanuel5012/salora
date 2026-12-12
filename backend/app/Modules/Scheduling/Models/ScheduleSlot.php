<?php

namespace App\Modules\Scheduling\Models;

use App\Support\Tenancy\TenantRecord;

class ScheduleSlot extends TenantRecord
{
    protected $fillable = ['facility_id','schedule_id','provider_membership_id','starts_at','ends_at','status'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }
}
