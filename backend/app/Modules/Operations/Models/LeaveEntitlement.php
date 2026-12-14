<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class LeaveEntitlement extends TenantRecord
{
    protected $fillable = ['membership_id','year','type','days_allowed'];

    protected function casts(): array
    {
        return ['days_allowed' => 'float', 'year' => 'integer'];
    }
}
