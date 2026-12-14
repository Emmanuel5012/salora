<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class PreAuthorization extends TenantRecord
{
    use Auditable;

    protected $table = 'pre_authorizations';

    protected $fillable = ['facility_id','patient_id','policy_id','insurer_id','number','description','estimated_minor','status','authorization_code','approved_minor',
        'valid_until','decision_note','requested_by','decided_by','decided_at'];

    protected function casts(): array
    {
        return ['description' => 'encrypted', 'estimated_minor' => 'integer', 'approved_minor' => 'integer', 'valid_until' => 'date:Y-m-d', 'decided_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['facility_id','patient_id','policy_id','insurer_id','number','estimated_minor','status','approved_minor','valid_until','requested_by','decided_by'];
    }

    /** An approval stays "approved" in the database; once its date passes it is no longer usable. */
    public function effectiveStatus(): string
    {
        return $this->status === 'approved' && $this->valid_until !== null && $this->valid_until->lt(now()->startOfDay()) ? 'expired' : $this->status;
    }
}
