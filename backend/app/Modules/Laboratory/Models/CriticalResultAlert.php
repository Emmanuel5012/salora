<?php

namespace App\Modules\Laboratory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class CriticalResultAlert extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','patient_id','result_id','request_id','ordered_by','summary','status','acknowledged_by','acknowledged_at','acknowledgement_note'];

    protected function casts(): array
    {
        return ['acknowledged_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['facility_id','result_id','request_id','status','acknowledged_by','acknowledged_at'];
    }
}
