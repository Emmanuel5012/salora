<?php

namespace App\Modules\Patients\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientDocument extends TenantRecord
{
    use Auditable;

    // patient_id is assigned by services (never mass-assigned from a request).
    protected $fillable = ['category','original_name','mime','size_bytes','sha256','storage_path','uploaded_by'];

    protected $hidden = ['storage_path'];

    protected function auditClear(): ?array
    {
        return ['category','mime','size_bytes','sha256'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }
}
