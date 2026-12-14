<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class EdResusEvent extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['resus_id','occurred_at','kind','detail','recorded_by'];

    protected function casts(): array
    {
        return ['detail' => 'encrypted', 'occurred_at' => 'datetime'];
    }
}
