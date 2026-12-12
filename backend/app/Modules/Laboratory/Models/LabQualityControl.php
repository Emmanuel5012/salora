<?php

namespace App\Modules\Laboratory\Models;

use App\Support\Tenancy\TenantRecord;

class LabQualityControl extends TenantRecord
{
    public $timestamps = false;

    protected $table = 'lab_quality_controls';

    protected $fillable = ['facility_id','parameter_id','level','lot_number','measured_value','acceptable_low','acceptable_high','outcome','performed_by','performed_at'];

    protected function casts(): array
    {
        return ['measured_value' => 'float','acceptable_low' => 'float','acceptable_high' => 'float','performed_at' => 'datetime'];
    }
}
