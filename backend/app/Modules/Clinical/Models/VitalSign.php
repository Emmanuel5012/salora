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
    /** Plausibility limits (reject impossible entries); shared by the online API and the offline-sync adapter. */
    public static function validationRules(): array
    {
        return [
            'recorded_at' => ['nullable', 'date', 'before_or_equal:+5 minutes', 'after_or_equal:-7 days'],
            'temperature_c' => ['nullable', 'numeric', 'between:25,45'], 'pulse_bpm' => ['nullable', 'integer', 'between:20,300'],
            'respiratory_rate' => ['nullable', 'integer', 'between:3,80'],
            'systolic_mmhg' => ['nullable', 'integer', 'between:40,300', 'required_with:diastolic_mmhg'],
            'diastolic_mmhg' => ['nullable', 'integer', 'between:20,200', 'lt:systolic_mmhg', 'required_with:systolic_mmhg'],
            'spo2_percent' => ['nullable', 'integer', 'between:30,100'], 'weight_kg' => ['nullable', 'numeric', 'between:0.3,500'],
            'height_cm' => ['nullable', 'numeric', 'between:20,260'], 'glucose_mmol_l' => ['nullable', 'numeric', 'between:0.5,60'],
            'pain_score' => ['nullable', 'integer', 'between:0,10'], 'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
