<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class EdResuscitation extends TenantRecord
{

    protected $fillable = ['visit_id','started_at','started_by','ended_at','ended_by','outcome','open_key'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime'];
    }
}
