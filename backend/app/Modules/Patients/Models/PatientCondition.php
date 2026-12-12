<?php

namespace App\Modules\Patients\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientCondition extends TenantRecord
{
    use Auditable;

    // patient_id is assigned by services (never mass-assigned from a request).
    protected $fillable = ['name','icd10_code','status','onset_date','recorded_by'];

    protected function casts(): array
    {
        return ['onset_date' => 'date:Y-m-d'];
    }

    protected function auditClear(): ?array
    {
        return ['icd10_code','status'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
