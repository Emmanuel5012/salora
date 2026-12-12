<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Encounter extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','department_id','patient_id','appointment_id','attending_membership_id','type','status','started_at','ended_at','chief_complaint','presenting_symptoms','disposition','follow_up_instructions','cancel_reason','created_by'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime', 'chief_complaint' => 'encrypted', 'presenting_symptoms' => 'encrypted', 'follow_up_instructions' => 'encrypted'];
    }

    protected function auditClear(): ?array
    {
        return ['type','disposition','appointment_id','attending_membership_id','department_id','ended_at','started_at'];
    }
}
