<?php

namespace App\Modules\Finance\Models;

use App\Modules\Audit\Concerns\Auditable;
use App\Support\Tenancy\TenantRecord;

class Invoice extends TenantRecord
{
    use Auditable;

    protected $fillable = ['facility_id','patient_id','encounter_id','currency','created_by','discount_reason','price_list_insurer_id'];

    protected function casts(): array
    {
        return ['subtotal_minor'=>'integer','discount_minor'=>'integer','total_minor'=>'integer','paid_minor'=>'integer','insurer_minor'=>'integer','credited_minor'=>'integer','taxable_minor'=>'integer','vat_minor'=>'integer','vat_rate_percent'=>'float', 'issued_at'=>'datetime','voided_at'=>'datetime'];
    }
}
