<?php

namespace App\Modules\Patients\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientContact extends TenantRecord
{
    use Auditable;

    // patient_id is assigned by services (never mass-assigned from a request).
    protected $fillable = ['kind','name','relationship','phone','phone_hash','email','is_primary'];

    protected function casts(): array
    {
        return ['is_primary' => 'boolean'];
    }

    protected $hidden = ['phone_hash'];

    protected function auditClear(): ?array
    {
        return ['kind','is_primary'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
