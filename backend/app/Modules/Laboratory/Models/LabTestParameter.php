<?php

namespace App\Modules\Laboratory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class LabTestParameter extends TenantRecord
{
    use Auditable;

    protected $fillable = ['test_id','code','name','unit','result_type','options','sort_order','delta_percent'];

    protected function casts(): array
    {
        return ['options' => 'array', 'delta_percent' => 'float'];
    }

    protected function auditClear(): ?array
    {
        return ['test_id','code','name','unit','result_type','options','sort_order','delta_percent'];
    }
}
