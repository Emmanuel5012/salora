<?php

namespace App\Modules\Operations\Models;

use App\Support\Database\StampsCreation;
use App\Support\Tenancy\TenantRecord;

class RecoveryObservation extends TenantRecord
{
    use StampsCreation;

    public $timestamps = false;

    protected $fillable = ['recovery_id','observed_at','aldrete_score','pain_score','note','recorded_by'];

    protected function casts(): array
    {
        return ['note' => 'encrypted', 'observed_at' => 'datetime'];
    }
}
