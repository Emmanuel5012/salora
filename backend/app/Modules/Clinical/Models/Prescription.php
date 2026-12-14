<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Prescription extends TenantRecord
{
    use Auditable;

    protected $fillable = ['encounter_id','patient_id','prescriber_user_id','status','allergy_override_reason','cancel_reason','dispensing_facility_id',
        'prescription_number','valid_until','replaces_prescription_id','duplicate_override_reason'];

    protected function casts(): array
    {
        return ['valid_until' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['prescriber_user_id','encounter_id','prescription_number','valid_until','replaces_prescription_id'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PrescriptionItem::class);
    }

    public function isExpired(): bool
    {
        return $this->valid_until !== null && $this->valid_until->isPast();
    }
}
