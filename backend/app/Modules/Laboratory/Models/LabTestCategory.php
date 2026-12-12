<?php

namespace App\Modules\Laboratory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class LabTestCategory extends TenantRecord
{
    use Auditable;

    protected $fillable = ['name'];


    protected function auditClear(): ?array
    {
        return ['name'];
    }
}
