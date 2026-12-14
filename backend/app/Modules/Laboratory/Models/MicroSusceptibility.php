<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

class MicroSusceptibility extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['isolate_id','antibiotic','interpretation','mic','zone_mm'];

    protected function casts(): array
    {
        return [];
    }
}
