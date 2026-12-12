<?php

namespace App\Modules\Patients\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientConsent extends TenantRecord
{
    use Auditable;

    // patient_id is assigned by services (never mass-assigned from a request).
    protected $fillable = ['type','granted','granted_at','revoked_at','recorded_by','notes'];

    protected function casts(): array
    {
        return ['granted' => 'boolean', 'granted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['type','granted','granted_at','revoked_at'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
