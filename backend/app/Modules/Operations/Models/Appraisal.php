<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Appraisal extends TenantRecord
{
    use Auditable;

    protected $fillable = ['membership_id','period_start','period_end','appraiser_user_id','ratings','overall','strengths','improvement_areas','goals','status','submitted_at','acknowledged_at','staff_comment'];

    protected function casts(): array
    {
        return ['ratings' => 'array', 'strengths' => 'encrypted', 'improvement_areas' => 'encrypted', 'goals' => 'encrypted', 'staff_comment' => 'encrypted',
            'period_start' => 'date:Y-m-d', 'period_end' => 'date:Y-m-d', 'submitted_at' => 'datetime', 'acknowledged_at' => 'datetime', 'overall' => 'float'];
    }

    protected function auditClear(): ?array
    {
        return ['membership_id','period_start','period_end','appraiser_user_id','overall','status','submitted_at','acknowledged_at'];
    }
}
