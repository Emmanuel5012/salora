<?php

namespace App\Modules\Finance\Models;

use App\Support\Tenancy\TenantRecord;

class Claim extends TenantRecord
{
    protected $fillable = ['facility_id','invoice_id','patient_id','policy_id','insurer_id','number','claimed_minor','created_by'];

    protected function casts(): array
    {
        return ['claimed_minor'=>'integer','approved_minor'=>'integer','settled_minor'=>'integer', 'submitted_at'=>'datetime','adjudicated_at'=>'datetime'];
    }
}
