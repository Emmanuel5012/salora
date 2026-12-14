<?php

namespace App\Modules\Scheduling\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Appointment extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','department_id','patient_id','provider_membership_id','slot_id','type','status','starts_at','ends_at','reason','cancel_reason','checked_in_at','created_by'];

    // reschedule_count is changed only by AppointmentService::reschedule.

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'checked_in_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['type', 'slot_id', 'starts_at', 'ends_at', 'provider_membership_id', 'department_id', 'cancel_reason'];
    }
}
