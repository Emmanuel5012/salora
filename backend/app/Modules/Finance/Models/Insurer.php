<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Insurer extends TenantRecord
{
    use Auditable;

    protected $fillable = ['code','name','type','contact_email','is_active','requires_preauth','filing_days'];

    protected function casts(): array
    {
        return ['is_active'=>'boolean','requires_preauth'=>'boolean','filing_days'=>'integer'];
    }
}
