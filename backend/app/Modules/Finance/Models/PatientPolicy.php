<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class PatientPolicy extends TenantRecord
{
    use Auditable;

    protected $fillable = ['patient_id', 'insurer_id', 'plan_name', 'member_number', 'member_number_index', 'coverage_percent', 'valid_from', 'valid_to', 'is_active', 'annual_deductible_minor', 'copay_fixed_minor'];

    protected $hidden = ['member_number_index'];

    protected function casts(): array
    {
        return ['member_number' => 'encrypted', 'is_active' => 'boolean', 'valid_from' => 'date:Y-m-d', 'valid_to' => 'date:Y-m-d'];
    }

    protected function auditClear(): ?array
    {
        return ['patient_id', 'insurer_id', 'coverage_percent', 'valid_from', 'valid_to', 'is_active'];
    }
}