<?php

namespace App\Modules\Clinical\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class PrescriptionItem extends TenantRecord
{
    use Auditable;

    protected $fillable = ['prescription_id','medication_id','medication_name','dose','route','frequency','duration_days','quantity','instructions'];

    protected function casts(): array
    {
        return ['quantity' => 'float'];
    }

    protected function auditClear(): ?array
    {
        return ['prescription_id','medication_id'];
    }
}
