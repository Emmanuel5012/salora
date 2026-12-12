<?php

namespace App\Modules\Patients\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientIdentifier extends TenantRecord
{
    use Auditable;

    // patient_id is assigned by services (never mass-assigned from a request).
    protected $fillable = ['type','value','value_hash','issuer'];

    protected function casts(): array
    {
        return ['value' => 'encrypted'];
    }

    protected $hidden = ['value_hash'];

    protected function auditClear(): ?array
    {
        return ['type'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
