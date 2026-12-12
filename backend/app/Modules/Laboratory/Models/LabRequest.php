<?php

namespace App\Modules\Laboratory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class LabRequest extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','patient_id','encounter_id','ordered_by','external_requester','priority','status','clinical_notes','cancel_reason'];

    protected function casts(): array
    {
        return ['clinical_notes' => 'encrypted'];
    }

    protected function auditClear(): ?array
    {
        return ['facility_id','encounter_id','ordered_by','priority'];
    }
}
