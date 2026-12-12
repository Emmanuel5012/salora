<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class CarePlanTask extends TenantRecord
{
    use Auditable;

    protected $fillable = ['care_plan_id','description','assigned_to','due_at','status','completed_at','completed_by'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['care_plan_id','assigned_to','due_at','completed_at','completed_by'];
    }
}
