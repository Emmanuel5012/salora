<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class AnaesthesiaRecord extends TenantRecord
{

    protected $fillable = ['case_id','technique','asa_class','emergency','pre_op_assessment','airway','started_at','recorded_by','finalized_at','finalized_by'];

    protected function casts(): array
    {
        return ['pre_op_assessment' => 'encrypted', 'airway' => 'encrypted', 'emergency' => 'boolean', 'started_at' => 'datetime', 'finalized_at' => 'datetime'];
    }
}
