<?php

namespace App\Modules\Operations\Models;

use App\Support\Tenancy\TenantRecord;

class CaseImplant extends TenantRecord
{

    protected $fillable = ['case_id','patient_id','facility_id','device_name','manufacturer','model_number','serial_number','lot_number','expiry_date','site','implanted_by','implanted_at','removed_at','removed_by','removal_note'];

    protected function casts(): array
    {
        return ['expiry_date' => 'date:Y-m-d', 'implanted_at' => 'datetime', 'removed_at' => 'datetime'];
    }
}
