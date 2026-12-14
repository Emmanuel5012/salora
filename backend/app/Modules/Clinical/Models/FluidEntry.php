<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class FluidEntry extends TenantRecord
{
    use Auditable;

    protected $fillable = ['encounter_id','patient_id','direction','kind','volume_ml','note','recorded_at','recorded_by','entered_in_error','error_reason'];

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime', 'entered_in_error' => 'boolean', 'volume_ml' => 'integer'];
    }

    protected function auditClear(): ?array
    {
        return ['encounter_id','patient_id','direction','kind','volume_ml','recorded_at','recorded_by','entered_in_error'];
    }
}
