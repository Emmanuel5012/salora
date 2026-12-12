<?php

namespace App\Modules\Patients\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientAddress extends TenantRecord
{
    use Auditable;

    // patient_id is assigned by services (never mass-assigned from a request).
    protected $fillable = ['type','line','city','lga','state','country_code','is_primary'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    protected function auditClear(): ?array
    {
        return ['type'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
