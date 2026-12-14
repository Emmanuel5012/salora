<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

class LabInstrument extends TenantRecord
{

    protected $fillable = ['facility_id','code','name','is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
