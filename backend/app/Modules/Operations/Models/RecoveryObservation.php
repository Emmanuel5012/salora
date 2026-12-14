<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class RecoveryObservation extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['recovery_id','observed_at','aldrete_score','pain_score','note','recorded_by'];

    protected function casts(): array
    {
        return ['note' => 'encrypted', 'observed_at' => 'datetime'];
    }
}
