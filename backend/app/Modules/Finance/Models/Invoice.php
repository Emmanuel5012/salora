<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Invoice extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','patient_id','encounter_id','currency','created_by','discount_reason'];

    protected function casts(): array
    {
        return ['subtotal_minor'=>'integer','discount_minor'=>'integer','total_minor'=>'integer','paid_minor'=>'integer','insurer_minor'=>'integer', 'issued_at'=>'datetime','voided_at'=>'datetime'];
    }
}
