<?php

namespace App\Modules\Operations\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class TrainingCourse extends TenantRecord
{
    use Auditable;

    protected $fillable = ['name','validity_months','mandatory','is_active'];

    protected function casts(): array
    {
        return ['mandatory' => 'boolean', 'is_active' => 'boolean'];
    }

    protected function auditClear(): ?array
    {
        return ['name','validity_months','mandatory','is_active'];
    }
}
