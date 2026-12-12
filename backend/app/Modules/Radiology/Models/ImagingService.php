<?php

namespace App\Modules\Radiology\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class ImagingService extends TenantRecord
{
    use Auditable;

    protected $fillable = ['code','name','modality','body_part','preparation_instructions','price_minor','currency','is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected function auditClear(): ?array
    {
        return ['code','name','modality','price_minor','is_active'];
    }
}
