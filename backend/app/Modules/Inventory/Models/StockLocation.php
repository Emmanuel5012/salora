<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class StockLocation extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','name','type','is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
