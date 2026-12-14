<?php

namespace App\Modules\Clinical\Models;

use App\Support\Tenancy\TenantRecord;

class MortuaryEvent extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['case_id','event','note','actor_user_id','occurred_at'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
