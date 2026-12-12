<?php

namespace App\Modules\Laboratory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class LabTest extends TenantRecord
{
    use Auditable;

    protected $fillable = ['category_id','code','name','specimen_type','container','collection_instructions','turnaround_hours','price_minor','currency','is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected function auditClear(): ?array
    {
        return ['code','name','specimen_type','price_minor','is_active','category_id'];
    }
}
