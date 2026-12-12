<?php

namespace App\Modules\Patients\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientAllergy extends TenantRecord
{
    use Auditable;

    // patient_id is assigned by services (never mass-assigned from a request).
    protected $fillable = ['allergen','reaction','severity','status','recorded_by'];



    protected function auditClear(): ?array
    {
        return ['severity','status'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
