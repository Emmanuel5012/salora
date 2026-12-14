<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class EncounterDiagnosis extends TenantRecord
{
    use Auditable;

    protected $fillable = ['encounter_id','patient_id','catalogue_id','system','code','description','type','is_primary','status','recorded_by','status_reason','status_changed_by','status_changed_at'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean', 'status_changed_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['system','code','type','is_primary','catalogue_id','status','status_changed_by'];
    }
}
