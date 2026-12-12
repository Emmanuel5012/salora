<?php

namespace App\Modules\Patients\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientGuardian extends TenantRecord
{
    use Auditable;

    // patient_id is assigned by services (never mass-assigned from a request).
    protected $fillable = ['guardian_name','relationship','phone','guardian_patient_id','is_legal_guardian'];

    protected function casts(): array
    {
        return ['is_legal_guardian' => 'boolean'];
    }

    protected function auditClear(): ?array
    {
        return ['is_legal_guardian'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
