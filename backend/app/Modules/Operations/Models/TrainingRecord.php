<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class TrainingRecord extends TenantRecord
{
    use Auditable;

    protected $fillable = ['membership_id','course_id','completed_on','expires_on','certificate_ref','recorded_by'];

    protected function casts(): array
    {
        return ['completed_on' => 'date:Y-m-d', 'expires_on' => 'date:Y-m-d'];
    }

    protected function auditClear(): ?array
    {
        return ['membership_id','course_id','completed_on','expires_on','recorded_by'];
    }
}
