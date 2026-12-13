<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Insurer extends TenantRecord
{
    use Auditable;

    protected $fillable = ['code','name','type','contact_email','is_active'];

    protected function casts(): array
    {
        return ['is_active'=>'boolean'];
    }
}
