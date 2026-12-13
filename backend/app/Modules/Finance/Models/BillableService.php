<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class BillableService extends TenantRecord
{
    use Auditable;

    protected $fillable = ['code','name','category','price_minor','currency','is_active'];

    protected function casts(): array
    {
        return ['price_minor'=>'integer','is_active'=>'boolean'];
    }
}
