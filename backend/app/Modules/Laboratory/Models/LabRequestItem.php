<?php

namespace App\Modules\Laboratory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class LabRequestItem extends TenantRecord
{
    use Auditable;

    protected $fillable = ['request_id','test_id','test_name','price_minor','status','cancel_reason','due_at'];

    protected function casts(): array
    {
        return ['due_at' => 'datetime'];
    }

    protected function auditClear(): ?array
    {
        return ['request_id','test_id','test_name','price_minor','due_at'];
    }
}
