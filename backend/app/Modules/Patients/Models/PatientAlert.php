<?php

namespace App\Modules\Patients\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientAlert extends TenantRecord
{
    use Auditable;

    // patient_id is assigned by services (never mass-assigned from a request).
    protected $fillable = ['type','severity','message','is_active','resolved_at','created_by'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'resolved_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['type','severity','is_active','resolved_at'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
