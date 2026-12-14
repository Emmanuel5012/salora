<?php

namespace App\Modules\Pharmacy\Models;

use App\Support\Tenancy\TenantRecord;

class DispensationVoid extends TenantRecord
{
    public $timestamps = false;

    protected $fillable = ['dispensation_id','reason','disposition','refund_method','refund_reference','refunded_minor','voided_by','voided_at','shift_id','approved_by'];

    protected function casts(): array
    {
        return ['voided_at' => 'datetime'];
    }
}
