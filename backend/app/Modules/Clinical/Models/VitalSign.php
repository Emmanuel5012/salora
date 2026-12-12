<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class VitalSign extends TenantRecord
{
    use Auditable;

    protected $table = 'vital_signs';

    protected $fillable = ['encounter_id','patient_id','recorded_at','temperature_c','pulse_bpm','respiratory_rate','systolic_mmhg','diastolic_mmhg','spo2_percent','weight_kg','height_cm','glucose_mmol_l','pain_score','notes','entered_in_error','error_reason','recorded_by'];

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime', 'entered_in_error' => 'boolean', 'temperature_c' => 'float', 'weight_kg' => 'float', 'height_cm' => 'float', 'glucose_mmol_l' => 'float'];
    }

    protected function auditClear(): ?array
    {
        return ['recorded_at','entered_in_error','recorded_by','encounter_id'];
    }
}
