<?php

namespace App\Modules\Radiology\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class ImagingRequest extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','patient_id','encounter_id','service_id','service_name','price_minor','ordered_by','external_requester','priority','status','clinical_indication','pregnancy_checked','scheduled_at','cancel_reason'];

    protected function casts(): array
    {
        return ['clinical_indication' => 'encrypted','pregnancy_checked' => 'boolean','scheduled_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['facility_id','encounter_id','service_id','service_name','ordered_by','priority','scheduled_at'];
    }
}
