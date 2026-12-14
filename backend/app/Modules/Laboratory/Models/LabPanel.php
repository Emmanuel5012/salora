<?php

namespace App\Modules\Laboratory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class LabPanel extends TenantRecord
{
    use Auditable;

    protected $fillable = ['code','name','is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected function auditClear(): ?array
    {
        return ['code','name','is_active'];
    }
}
