<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

class MicroIsolate extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['report_id','organism','colony_count','position'];

    protected function casts(): array
    {
        return [];
    }
}
