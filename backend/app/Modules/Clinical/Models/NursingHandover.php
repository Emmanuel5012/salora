<?php

namespace App\Modules\Clinical\Models;

use App\Support\Tenancy\TenantRecord;

class NursingHandover extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['encounter_id','patient_id','from_user_id','to_user_id','summary'];

    protected function casts(): array
    {
        return ['summary' => 'encrypted'];
    }
}
