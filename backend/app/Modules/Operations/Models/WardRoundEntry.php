<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class WardRoundEntry extends TenantRecord
{
    use Auditable;

    protected $fillable = ['round_id','admission_id','patient_id','seen_by','seen_at','note','plan','needs_review'];

    protected function casts(): array
    {
        return ['note' => 'encrypted', 'plan' => 'encrypted', 'seen_at' => 'datetime', 'needs_review' => 'boolean'];
    }

    protected function auditClear(): ?array
    {
        return ['round_id','admission_id','patient_id','seen_by','seen_at','needs_review'];
    }
}
