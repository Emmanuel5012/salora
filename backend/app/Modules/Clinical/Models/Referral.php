<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Referral extends TenantRecord
{
    use Auditable;

    protected $fillable = ['encounter_id','patient_id','to_facility_id','to_name','specialty','urgency','reason','status','created_by',
        'referral_number','status_reason','outcome','responded_by','responded_at','closed_at','consent_basis','consent_override_reason'];

    protected function casts(): array
    {
        return ['reason' => 'encrypted', 'outcome' => 'encrypted', 'consent_override_reason' => 'encrypted', 'responded_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['to_facility_id','urgency','specialty','referral_number','status','responded_by','closed_at','consent_basis'];
    }
}
