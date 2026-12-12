<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Referral extends TenantRecord
{
    use Auditable;

    protected $fillable = ['encounter_id','patient_id','to_facility_id','to_name','specialty','urgency','reason','status','created_by'];

    protected function casts(): array
    {
        return ['reason' => 'encrypted'];
    }

    protected function auditClear(): ?array
    {
        return ['to_facility_id','urgency','specialty'];
    }
}
