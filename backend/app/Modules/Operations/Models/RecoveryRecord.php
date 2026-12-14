<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class RecoveryRecord extends TenantRecord
{

    protected $fillable = ['case_id','arrived_at','arrived_by','discharged_at','discharged_by','discharged_to','override_reason'];

    protected function casts(): array
    {
        return ['override_reason' => 'encrypted', 'arrived_at' => 'datetime', 'discharged_at' => 'datetime'];
    }
}
